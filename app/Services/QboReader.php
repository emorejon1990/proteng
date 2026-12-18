<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

class QboReader extends QuickBooksReadGateway
{
    public function __construct(private QuickBooksService $service)
    {
        parent::__construct($service);
    }

    private ?string $access = null;

    public function authorizeRead(): void
    {
        if ($this->access !== null) {
            return;
        }
        $realm = $this->realm();
        if (! ctype_digit($realm) || $realm !== config('qbo.realm')) {
            throw new QboFailure('realm');
        }
        try {
            $ds = $this->service->ds($realm);
            $this->access = $ds->getServiceContext()->IppConfiguration->Security->getAccessToken();
        } catch (\Throwable) {
            throw new QboFailure('oauth');
        }
    }

    private function get(string $path, array $query = []): array
    {
        $realm = $this->realm();
        if (! ctype_digit($realm) || $realm !== config('qbo.realm')) {
            throw new QboFailure('realm');
        }
        $key = 'qbo:reads:'.$realm;
        if (RateLimiter::tooManyAttempts($key, 400)) {
            throw new QboFailure('throttle', true, 60);
        }
        RateLimiter::hit($key, 60);
        $this->authorizeRead();
        $token = $this->access;
        $host = strtolower(trim(config('services.quickbooks.env'))) === 'production' ? 'quickbooks.api.intuit.com' : 'sandbox-quickbooks.api.intuit.com';
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(5)->timeout(15)
                ->get("https://{$host}/v3/company/{$realm}/{$path}", $query);
        } catch (ConnectionException $e) {
            throw new QboFailure(str_contains($e->getMessage(), 'timed out') ? 'timeout' : 'transport', true);
        }
        $code = $response->status();
        if ($code === 429) {
            $delay = max(60, (int) $response->header('Retry-After'));
            throw new QboFailure('rate', true, $delay);
        }
        if (in_array($code, [401, 403])) {
            throw new QboFailure('oauth', $code === 401);
        }
        if ($code >= 500 || $code === 408) {
            throw new QboFailure('upstream', true);
        }
        if (! $response->successful() || ! is_array($response->json()) || $response->json('Fault')) {
            throw new QboFailure('invalid_response');
        }
        Cache::put('qbo.read.'.$realm, now()->toDateTimeString(), 86400);

        return $response->json();
    }

    public function invalidateAccess(): void
    {
        if ($this->access !== null) {
            Cache::forget('quickbooks.valid.'.hash('sha256', $this->access));
            $this->access = null;
        }
    }

    public function find(string $entity, string $id): array
    {
        $this->validateEntity($entity);
        self::entityRef($id);
        $row = $this->get(strtolower($entity).'/'.$id)[$entity] ?? null;
        if (! is_array($row) || self::entityRef($row['Id'] ?? null) !== $id) {
            throw new QboFailure('identity');
        }

        return $row;
    }

    private function validateEntity(string $entity): void
    {
        if (! in_array($entity, ['Customer', 'Item', 'Invoice'], true)) {
            throw new QboFailure('entity');
        }
    }

    public function ids(string $entity, int $position, int $size): array
    {
        $this->validateEntity($entity);
        $where = $entity === 'Invoice' ? '' : ' WHERE Active IN (true, false)';
        $data = $this->get('query', ['query' => "SELECT * FROM {$entity}{$where} ORDERBY Id STARTPOSITION {$position} MAXRESULTS {$size}"]);
        if (($data['QueryResponse']['startPosition'] ?? $position) != $position) {
            throw new QboFailure('coverage');
        }

        return $this->rows($data['QueryResponse'] ?? null, $entity);
    }

    private function rows(mixed $block, string $entity): array
    {
        if (! is_array($block) || array_diff(array_keys($block), [$entity, 'startPosition', 'maxResults', 'totalCount'])) {
            throw new QboFailure('coverage');
        }
        if (array_key_exists($entity, $block) && ! is_array($block[$entity])) {
            throw new QboFailure('coverage');
        }
        $rows = $block[$entity] ?? [];
        if (! is_array($rows) || ! array_is_list($rows) || ($block['maxResults'] ?? count($rows)) != count($rows) || ($block['totalCount'] ?? 0) > count($rows)) {
            throw new QboFailure('coverage');
        }

        return $rows;
    }

    public function changes(string $entity, CarbonImmutable $since, CarbonImmutable $until): array
    {
        $this->validateEntity($entity);
        $read = function ($from) use ($entity) {
            $data = $this->get('cdc', ['entities' => $entity, 'changedSince' => $from->toIso8601String()]);
            $blocks = $data['CDCResponse'] ?? null;
            if (! is_array($blocks) || count($blocks) !== 1 || ! is_array($queries = $blocks[0]['QueryResponse'] ?? null) || count($queries) !== 1) {
                throw new QboFailure('coverage');
            }

            return $this->rows($queries[0], $entity);
        };
        $rows = $read($since);
        if (count($rows) >= 1000) {
            // CDC has no upper bound. A shorter suffix cannot prove coverage of the prefix.
            $read($since->average($until));
            throw new QboFailure('coverage');
        }

        return $rows;
    }
}
