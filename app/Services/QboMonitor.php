<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\QuickbooksToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class QboMonitor
{
    public function __construct(private QboEngine $engine) {}

    public function snapshot(int $page = 1, ?int $selected = null, int $detailPage = 1): array
    {
        $realm = config('qbo.realm');
        $runs = DB::table('qbo_runs')->where('realm', $realm);
        $active = (clone $runs)->whereNotNull('active')->get();
        $cards = [];
        $errors = 0;
        $dates = [];
        $oauth = false;
        foreach (['Customer' => 'Customers', 'Item' => 'Products', 'Invoice' => 'Invoices'] as $entity => $label) {
            $history = (clone $runs)->where('entity', $entity)->latest('id');
            $current = (clone $history)->first();
            $previous = (clone $history)->whereIn('mode', ['full', 'cdc'])->first();
            $baseline = (clone $history)->where('mode', 'full')->whereIn('status', ['completed', 'partial'])->first();
            $last = $this->engine->latest($entity);
            $next = null;
            if (config('qbo.enabled') && ! $current?->active) {
                $due = $this->engine->nextDue($entity, $previous, $baseline);
                $next = $due->isFuture() ? $due->ceilMinute()->toDateTimeString() : 'Next scheduler check';
                $dates[] = $next === 'Next scheduler check' ? '' : $next;
            }
            $counts = $this->counts($current?->id);
            $errors += max((int) (bool) $current?->error, $counts['failed']);
            $oauth = $oauth || $current?->error === 'oauth';
            $tone = match (true) {
                ! $current => 'gray',
                (bool) $current->error || $counts['failed'] > 0 => 'danger',
                $current->active !== null || $counts['review'] + $counts['conflict'] > 0 => 'warning',
                default => 'success',
            };
            $cards[$entity] = compact('label', 'current', 'last', 'next', 'counts', 'tone');
        }
        $nextRun = $dates ? (min($dates) ?: 'Next scheduler check') : (config('qbo.enabled') ? 'After current runs' : 'Manual only');
        $success = (clone $runs)->where('status', 'completed')->max('finished');
        // Operational reviews remain open even when the next CDC window is empty.
        $open = Invoice::where('realm_id', $realm)
            ->whereIn('operation_status', ['requires_review', 'sync_conflict'])
            ->selectRaw('operation_status, count(*) as n')->groupBy('operation_status')->pluck('n', 'operation_status');
        $worker = Cache::get('qbo.worker');
        $tick = Cache::get('qbo.scheduler');
        $stalled = $active->contains(fn ($r) => $r->due <= now()->toDateTimeString() && now()->parse($r->updated_at)->addMinutes(5)->isPast());
        $health = [
            ['Automation', config('qbo.enabled') ? 'Enabled' : 'Off', config('qbo.enabled') ? 'success' : 'gray'],
            ['Scheduler', ...$this->heartbeat($tick, 180, config('qbo.enabled'))],
            ['Queue worker', ...$this->heartbeat($worker, 120, $stalled)],
        ];
        $linked = $realm && (string) QuickbooksToken::latest()->value('realm_id') === $realm;
        $read = Cache::get('qbo.read.'.$realm);
        $health[] = ['QuickBooks', ...match (true) {
            ! $linked => ['Check company link', 'danger'],
            $oauth => ['Reconnect QuickBooks', 'danger'],
            Cache::has('qbo.connection_error') => ['Check scheduling', 'warning'],
            ! $read => ['Linked · awaiting read', 'gray'],
            default => ['Last read '.$read, 'success'],
        }];
        try {
            $depth = Queue::connection('database')->size('quickbooks');
        } catch (\Throwable) {
            $depth = null;
        }
        $history = (clone $runs)->latest('id')->simplePaginate(10, ['*'], 'runs', max(1, $page));
        $detail = $selected ? (clone $runs)->find($selected) : null;
        $issues = $detail ? DB::table('qbo_entries')->where('run_id', $detail->id)
            ->where(fn ($q) => $q->where('review', true)->orWhere('result', 'failed'))
            ->orderBy('id')->simplePaginate(20, ['*'], 'issues', max(1, $detailPage)) : null;
        $incidents = $detail ? DB::table('qbo_incidents')->where('run_id', $detail->id)->latest('id')->simplePaginate(20, ['*'], 'events', max(1, $detailPage)) : null;

        return compact('health', 'active', 'cards', 'success', 'nextRun', 'errors', 'depth', 'history', 'detail', 'issues', 'incidents', 'stalled', 'open');
    }

    private function heartbeat(?string $time, int $seconds, bool $expected): array
    {
        if ($time && now()->parse($time)->addSeconds($seconds)->isFuture()) {
            return ['Active', 'success'];
        }

        return $expected ? ['Check service', 'danger'] : ['Unverified', 'gray'];
    }

    private function counts(?int $id): array
    {
        $totals = array_fill_keys(['identified', 'synced', 'created', 'updated', 'unchanged', 'failed', 'pending', 'review', 'conflict', 'excluded', 'missing', 'deleted'], 0);
        if (! $id) {
            return $totals;
        }
        $groups = DB::table('qbo_entries')->where('run_id', $id)->selectRaw('result, operation, review, count(*) as n')->groupBy('result', 'operation', 'review')->get();
        foreach ($groups as $group) {
            $n = (int) $group->n;
            $totals['identified'] += $n;
            if ($group->result !== 'review') {
                $totals[$group->result] += $n;
            }
            if (in_array($group->result, ['created', 'updated', 'unchanged'])) {
                $totals['synced'] += $n;
            }
            if ($group->operation === 'sync_conflict') {
                $totals['conflict'] += $n;
            } elseif ($group->review) {
                $totals['review'] += $n;
            }
            if ($group->operation === 'out_of_scope' && $group->result !== 'excluded') {
                $totals['excluded'] += $n;
            }
        }

        return $totals;
    }

    public static function explain(?string $reason): string
    {
        return match ($reason) {
            'oauth' => 'Reconnect QuickBooks using the original company.',
            'realm' => 'The company does not match the configured catalog.',
            'coverage' => 'The response was incomplete. Run a reconciliation.',
            'rate','throttle' => 'Request limit reached. Wait for the next attempt.',
            'transport','upstream','timeout' => 'QuickBooks did not respond normally.',
            'identity','ambiguous' => 'Check the QuickBooks ID and local mapping.',
            'invalid_response','data' => 'Check the source record and its references.',
            'deleted' => 'Deleted in QuickBooks. Local history retained.',
            'missing' => 'Missing from the full scan. Verify in QuickBooks.',
            'records' => 'Some records need attention.',
            'interrupted' => 'Processing was interrupted repeatedly.',
            'database' => 'Check database availability.',
            'sync_conflict' => 'The invoice conflicts with a linked operation.',
            'requires_review' => 'Review the invoice before assigning operations.',
            default => 'Review this record before retrying.',
        };
    }
}
