<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

class QboScheduler
{
    public function __invoke(QboEngine $engine): void
    {
        Cache::put('qbo.scheduler', now()->toIso8601String(), 86400);
        if (! Schema::hasTable('qbo_incidents')) {
            return;
        }
        $depth = Queue::connection('database')->size('quickbooks');
        Cache::put('qbo.depth', $depth, 180);
        if ($depth > 10 && Cache::add('qbo.backlog', true, 900)) {
            Log::warning('QBO queue backlog', ['jobs' => $depth]);
        }
        $stalled = DB::table('qbo_runs')->whereNotNull('active')->where('due', '<=', now())->where('updated_at', '<', now()->subMinutes(5))->get();
        foreach ($stalled as $run) {
            Log::warning('QBO worker or queue stalled', ['run' => $run->id]);
            // The dedicated queue already contains work. Avoid piling up rescue jobs while offline.
            if ($depth > 0) {
                continue;
            }
            if (DB::table('qbo_runs')->where('id', $run->id)->where('updated_at', $run->updated_at)->update(['updated_at' => now()])) {
                $engine->dispatch($run->id);
            }
        }
        if (! config('qbo.enabled')) {
            return;
        }
        try {
            foreach (array_keys(QboEngine::MODELS) as $entity) {
                $engine->enqueue($entity, scheduled: true);
                $last = $engine->latest($entity);
                if ($last && now()->parse($last->started)->addMinutes(3 * max(1, config("qbo.minutes.$entity")))->isPast() && Cache::add('qbo.stale.'.$entity, true, 3600)) {
                    Log::warning('QBO checkpoint stalled', ['entity' => $entity]);
                }
            }
            Cache::forget('qbo.connection_error');
        } catch (\Throwable) {
            Cache::put('qbo.connection_error', true, 3600);
            if (Cache::add('qbo.alert', true, 900)) {
                Log::warning('QBO scheduling failed. Check connection, realm and database.');
            }
        }
    }
}
