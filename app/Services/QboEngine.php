<?php

namespace App\Services;

use App\Jobs\QboBatch;
use App\Models\Asset;
use App\Models\Customer;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class QboEngine
{
    public const MODELS = ['Customer' => Customer::class, 'Item' => Asset::class, 'Invoice' => Invoice::class];

    public function __construct(private QboReader $reader, private QuickBooksSyncLock $lock, private CustomerSyncService $customers, private AssetSyncService $assets) {}

    public function guard(string $realm): void
    {
        if (! $realm || $realm !== config('qbo.realm') || $this->reader->realm() !== $realm ||
        DB::table('qbo_runs')->where('realm', '!=', $realm)->exists() ||
        Invoice::whereNotNull('realm_id')->where('realm_id', '!=', $realm)->exists()) {
            throw new QboFailure('realm');
        }
        $this->lock->assertOwned();
    }

    public function latest(string $entity, ?string $mode = null)
    {
        return DB::table('qbo_runs')->where('realm', config('qbo.realm'))->where('entity', $entity)
            ->where('status', 'completed')->whereIn('mode', $mode ? [$mode] : ['full', 'cdc'])->latest('id')->first();
    }

    public function enqueue(string $entity, bool $full = false, ?string $id = null, bool $scheduled = false): ?int
    {
        if (! isset(self::MODELS[$entity])) {
            throw new QboFailure('entity');
        }
        $realm = config('qbo.realm');
        $this->guard($realm);
        if ($id !== null) {
            QuickBooksReadGateway::entityRef($id);
        }

        return DB::transaction(function () use ($entity, $realm, $full, $id, $scheduled) {
            $now = CarbonImmutable::now('UTC');
            $active = $realm.':'.$entity;
            $last = $this->latest($entity);
            if (DB::table('qbo_runs')->where('active', $active)->exists()) {
                return null;
            }
            $history = DB::table('qbo_runs')->where('realm', $realm)->where('entity', $entity)->whereIn('mode', ['full', 'cdc']);
            $previous = (clone $history)->latest('id')->first();
            $baseline = (clone $history)->where('mode', 'full')->whereIn('status', ['completed', 'partial'])->latest('id')->first();
            $days = max(1, (int) config('qbo.full_days'));
            $minutes = max(1, (int) config("qbo.minutes.$entity"));
            // A partial scan is not a checkpoint. Carry its outstanding IDs into the next window.
            $source = (clone $history)->whereIn('status', ['completed', 'partial'])->latest('id')->first();
            $carry = $source?->status === 'partial' ? $source->id : null;
            $from = max($last?->started, $baseline?->started);
            $full = $full || ! $baseline || CarbonImmutable::parse($baseline->started)->addDays($days)->lte($now)
            || CarbonImmutable::parse($from)->subSeconds(max(1, config('qbo.overlap')))->lte($now->subDays(30));
            if ($scheduled && $previous) {
                if ($previous->status === 'failed') {
                    if ($previous->error === 'coverage' && $previous->mode === 'cdc') {
                        $full = true;
                    } elseif (in_array($previous->error, ['transport', 'upstream', 'timeout', 'rate', 'throttle', 'interrupted'])) {
                        if (CarbonImmutable::parse($previous->finished)->addMinutes(max(30, $minutes))->gt($now)) {
                            return null;
                        }
                    } elseif (CarbonImmutable::parse($previous->finished)->addDays($days)->gt($now)) {
                        return null;
                    }
                } elseif (! $full && CarbonImmutable::parse($previous->started)->addMinutes($minutes)->gt($now)) {
                    return null;
                }
            }
            $run = DB::table('qbo_runs')->insertGetId(['realm' => $realm, 'entity' => $entity, 'mode' => $id !== null ? 'single' : ($full ? 'full' : 'cdc'), 'active' => $active, 'checkpoint' => $last?->started, 'scan_from' => $from, 'carry_run' => $carry, 'due' => $now, 'created_at' => $now, 'updated_at' => $now, 'discovered' => $id !== null, 'automatic' => $scheduled]);
            if ($id !== null) {
                DB::table('qbo_entries')->insert(['run_id' => $run, 'remote' => $id]);
            }
            $this->dispatch($run);

            return $run;
        });
    }

    public function retry(string $entity): ?int
    {
        $source = DB::table('qbo_runs')->where('realm', config('qbo.realm'))->where('entity', $entity)->latest('id')->first();
        if (! $source || ! in_array($source->status, ['failed', 'partial'])) {
            return null;
        }
        if ($source->mode === 'single') {
            $id = DB::table('qbo_entries')->where('run_id', $source->id)->value('remote');

            return $this->enqueue($entity, id: $id);
        }

        // Replay the unconfirmed window. This also captures changes since the failure.
        return $this->enqueue($entity, ($source->mode === 'full' && $source->status === 'failed') || $source->error === 'coverage');
    }

    public function dispatch(int $run, int $seconds = 0): void
    {
        QboBatch::dispatch($run)->onConnection('database')->onQueue('quickbooks')->delay(now()->addSeconds($seconds))->afterCommit();
    }

    public function step(int $id): void
    {
        $this->lock->run(function () use ($id) {
            $query = DB::table('qbo_runs')->where('id', $id)->whereNotNull('active')->where('due', '<=', now());
            $run = $query->first();
            if (! $run) {
                return;
            }
            $cooldown = Cache::get('qbo.cooldown.'.$run->realm, 0) - now()->timestamp;
            if ($cooldown > 0) {
                $query->update(['due' => now()->addSeconds($cooldown), 'updated_at' => now()]);
                $this->dispatch($id, $cooldown);

                return;
            }
            $entries = DB::table('qbo_entries')->where('run_id', $id);
            $size = max(1, min(25, (int) config('qbo.batch')));
            $deadline = microtime(true) + 35;
            $entry = null;
            try {
                $this->guard($run->realm);
                $run->started ??= now('UTC')->toDateTimeString();
                $query->update(['status' => 'running', 'started' => $run->started, 'updated_at' => now(), 'error' => null]);
                if (! $run->discovered) {
                    if ($run->attempts >= 5) {
                        throw new QboFailure('interrupted');
                    }
                    $query->increment('attempts');
                    $this->discover($run, $size);
                } else {
                    foreach ((clone $entries)->where('result', 'pending')->orderBy('id')->limit($size)->get() as $entry) {
                        $record = DB::table('qbo_entries')->where('id', $entry->id);
                        $record->increment('attempts');
                        try {
                            if ($entry->attempts >= 5) {
                                throw new QboFailure('interrupted');
                            }
                            if ($entry->action === 'read') {
                                $this->reader->authorizeRead();
                            }
                            DB::transaction(function () use ($run, $entry, $record) {
                                $result = $this->process($run, $entry);
                                $this->guard($run->realm);
                                $record->update($result);
                            });
                        } catch (\Throwable $e) {
                            $failure = $this->failure($e);
                            if (in_array($failure->reason, ['realm', 'oauth', 'lock', 'throttle', 'rate']) || ($failure->temporary && $entry->attempts < 4)) {
                                throw $failure;
                            }
                            $this->guard($run->realm);
                            $record->update(['result' => 'failed', 'error' => $failure->reason]);
                        }
                        $entry = null;
                        if (microtime(true) >= $deadline) {
                            break;
                        }
                    }
                    if (! (clone $entries)->where('result', 'pending')->exists()) {
                        $this->guard($run->realm);
                        $bad = (clone $entries)->where('result', 'failed')->exists();
                        $query->update(['status' => $bad ? 'partial' : 'completed', 'finished' => now(), 'active' => null, 'error' => $bad ? 'records' : null, 'updated_at' => now()]);
                        if ($bad) {
                            Log::warning('QBO partial', ['run' => $id]);
                        }

                        return;
                    }
                }
                $this->dispatch($id);
            } catch (\Throwable $e) {
                $failure = $this->failure($e);
                // Persist shared backoff and token invalidation after the record transaction rolls back.
                if ($failure->reason === 'rate') {
                    Cache::put('qbo.cooldown.'.$run->realm, now()->timestamp + $failure->delay, $failure->delay);
                }
                if ($failure->reason === 'oauth') {
                    $this->reader->invalidateAccess();
                }
                $attempt = ($entry?->attempts ?? $run->attempts) + 1;
                $this->lock->assertOwned();
                if ($failure->temporary && $attempt < 5) {
                    $delay = max($failure->delay, 5 * 2 ** $attempt) + random_int(1, 8);
                    $query->update(['due' => now()->addSeconds($delay), 'error' => $failure->reason, 'retries' => $run->retries + 1, 'updated_at' => now()]);
                    $this->dispatch($id, $delay);
                } else {
                    $query->update(['status' => 'failed', 'error' => $failure->reason, 'active' => null, 'finished' => now(), 'updated_at' => now()]);
                    Log::warning('QBO stopped', ['run' => $id, 'reason' => $failure->reason]);
                }
            }
        }, false, 85);
    }

    private function failure(\Throwable $e): QboFailure
    {
        if ($e instanceof QboFailure) {
            return $e;
        }
        if ($e instanceof QueryException) {
            return new QboFailure('database', in_array((string) $e->getCode(), ['40001', '1205', '1213']));
        }

        return new QboFailure($e instanceof InvoiceDataException ? 'data' : 'processing');
    }

    private function discover(object $run, int $size): void
    {
        $entity = $run->entity;
        $full = $run->mode === 'full';
        $rows = $full ? $this->reader->ids($entity, $run->position, $size) :
        $this->reader->changes($entity, CarbonImmutable::parse($run->scan_from)->subSeconds(max(1, config('qbo.overlap'))), CarbonImmutable::parse($run->started));
        $done = ! $full || count($rows) < $size;
        if ($full && count($rows) > $size) {
            throw new QboFailure('coverage');
        }
        DB::transaction(function () use ($run, $rows, $done, $full, $entity) {
            $this->guard($run->realm);
            $items = [];
            foreach ($rows as $row) {
                $remote = QuickBooksReadGateway::entityRef($row['Id'] ?? null);
                $items[$remote] = ['run_id' => $run->id, 'remote' => $remote, 'action' => strtolower($row['status'] ?? '') === 'deleted' ? 'deleted' : 'read', 'version' => isset($row['SyncToken']) ? (string) $row['SyncToken'] : null];
            }
            if ($full && (count($items) !== count($rows) || DB::table('qbo_entries')->where('run_id', $run->id)->whereIn('remote', array_keys($items))->exists())) {
                throw new QboFailure('coverage');
            }
            if (! $full && $run->carry_run) {
                foreach (DB::table('qbo_entries')->where('run_id', $run->carry_run)->where('result', 'failed')->cursor() as $failed) {
                    $remote = $failed->remote;
                    $items[$remote] ??= ['run_id' => $run->id, 'remote' => $remote, 'action' => $failed->action, 'version' => $failed->version];
                    if ($run->automatic && $items[$remote]['action'] === 'read' && $items[$remote]['version'] === $failed->version && in_array($failed->error, ['data', 'ambiguous', 'identity', 'processing'])) {
                        $items[$remote]['result'] = 'failed';
                        $items[$remote]['error'] = $failed->error;
                    }
                }
            }
            foreach (array_chunk(array_values($items), 100) as $chunk) {
                $records = array_map(fn ($item) => $item + ['result' => 'pending', 'error' => null], $chunk);
                DB::table('qbo_entries')->upsert($records, ['run_id', 'remote'], ['action', 'version', 'result', 'error']);
            }
            if ($done && $full) {
                $missing = self::MODELS[$entity]::query()->whereNotNull('quickbooks_id')->whereNotIn('quickbooks_id', DB::table('qbo_entries')->select('remote')->where('run_id', $run->id))
                    ->selectRaw("? as run_id, quickbooks_id, 'missing' as action", [$run->id])->distinct();
                DB::table('qbo_entries')->insertUsing(['run_id', 'remote', 'action'], $missing->toBase());
            }
            DB::table('qbo_runs')->where('id', $run->id)->update(['position' => $run->position + count($rows), 'discovered' => $done, 'attempts' => 0, 'error' => null, 'updated_at' => now()]);
            $this->guard($run->realm);
        });
    }

    private function process(object $run, object $entry): array
    {
        $entity = $run->entity;
        $id = $entry->remote;
        $model = self::MODELS[$entity];
        $matches = $model::where('quickbooks_id', $id)->limit(2)->get();
        if ($matches->count() > 1) {
            throw new QboFailure('ambiguous');
        }
        $existing = $matches->first();
        if ($entry->action !== 'read') {
            if ($existing instanceof Invoice) {
                if ($existing->sync_error !== $entry->action) {
                    $existing->update(['sync_status' => 'failed', 'sync_error' => $entry->action, 'operation_status' => $existing->work_order_id ? 'sync_conflict' : 'requires_review']);
                    $existing->events()->create(['event' => 'QuickBooks '.$entry->action, 'metadata' => ['run' => $run->id]]);
                }
            }

            return ['result' => $entry->action, 'review' => true];
        }
        $row = $this->reader->find($entity, $id);
        if (QuickBooksReadGateway::entityRef($row['Id'] ?? null) !== $id) {
            throw new QboFailure('identity');
        }
        $this->guard($run->realm);
        if ($entity === 'Invoice') {
            $service = new InvoiceSyncService($this->reader, $this->customers, app(InvoiceRequirements::class), $this->assets);
            $status = $service->syncPayload($row, $run->realm);
            if ($status === 'failed') {
                throw new QboFailure('data');
            }
            if ($status === 'excluded' || ($status === 'review' && ! $existing && ! Invoice::where('quickbooks_id', $id)->exists())) {
                return ['result' => $status, 'review' => $status === 'review'];
            }
            $changed = ! InvoiceSyncService::payloadMatches($existing?->raw_payload, $row);
            $review = $status === 'review';
        } else {
            if ($entity === 'Customer' && empty($row['DisplayName'])) {
                throw new QboFailure('data');
            }
            if ($entity === 'Item' && empty($row['Type'])) {
                throw new QboFailure('data');
            }
            $saved = $entity === 'Item' ? $this->assets->import($row) : $this->customers->import($row);
            if (! $saved) {
                return ['result' => 'excluded', 'review' => (bool) $existing];
            }
            $changed = $saved->wasChanged();
            $review = false;
        }

        return ['result' => ! $existing ? 'created' : ($changed ? 'updated' : 'unchanged'), 'review' => $review];
    }
}
