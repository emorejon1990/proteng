@php
    $engine = app(\App\Services\QboEngine::class);
    $runs = DB::table('qbo_runs')->where('realm', config('qbo.realm'));
    $heartbeat = Cache::get('qbo.scheduler');
    $worker = Cache::get('qbo.worker');
    $connected = config('qbo.realm') && (string) \App\Models\QuickbooksToken::latest()->value('realm_id') === config('qbo.realm');
@endphp
<section wire:poll.30s class="space-y-4 rounded-xl bg-white p-5 shadow-sm dark:bg-gray-900">
    <h2 class="text-lg font-semibold">QuickBooks · {{ config('qbo.enabled') ? 'Automatic' : 'Manual only' }}</h2>
    <p>{{ !$connected || Cache::has('qbo.connection_error') ? 'Check connection and company' : 'Company linked · OAuth verified on read' }}
        · Scheduler {{ $heartbeat && now()->parse($heartbeat)->addMinutes(3)->isFuture() ? 'active' : 'unverified' }}
        · Last successful read {{ Cache::get('qbo.read.'.config('qbo.realm'), 'unknown') }}
        · Last worker activity {{ $worker ?? 'unknown' }} · Queue depth {{ Cache::get('qbo.depth','unknown') }}</p>
    <p>All times UTC. {{ (clone $runs)->whereNotNull('active')->count() }} active runs.
        @if ((clone $runs)->whereNotNull('active')->where('updated_at','<',now()->subMinutes(5))->exists()) Check worker backlog. @endif
    </p>
    @foreach (['Customer'=>'Customers','Item'=>'Products','Invoice'=>'Invoices'] as $entity=>$label)
        @php
            $last = $engine->latest($entity);
            $current = (clone $runs)->where('entity',$entity)->latest('id')->first();
            $next = $last ? now()->parse($last->started)->addMinutes(max(1,config("qbo.minutes.$entity"))) : now();
        @endphp
        <div class="border-t pt-3">
            <h3 class="font-semibold">{{ $label }} · {{ $current?->status ?? 'Never run' }}</h3>
            <p>Last success {{ $last?->finished ?? '—' }} · Checkpoint {{ $last?->started ?? '—' }}
                · Next {{ !config('qbo.enabled') ? 'manual' : ($current?->active ? 'in queue' : ($current?->error ? 'check errors' : $next->toDateTimeString())) }}</p>
            @if ($current)
                @php
                    $entries = DB::table('qbo_entries')->where('run_id',$current->id);
                    $counts = (clone $entries)->selectRaw('result, count(*) as n')->groupBy('result')->pluck('n','result');
                @endphp
                <p>#{{ $current->id }} · {{ $current->mode }} · {{ $current->started ?? 'queued' }}
                    · {{ $current->finished && $current->started ? (int) now()->parse($current->started)->diffInSeconds($current->finished).' s' : '—' }}
                    · {{ $counts->sum() }} identified
                    @foreach (['created','updated','unchanged','excluded','failed','pending','deleted','missing'] as $result)
                        · {{ $counts[$result] ?? 0 }} {{ $result }}
                    @endforeach
                    · {{ (clone $entries)->where('review',true)->count() }} for review · {{ $current->error }}</p>
            @endif
        </div>
    @endforeach
    <details><summary>History and errors · latest 30 runs</summary>
        @foreach ((clone $runs)->latest('id')->limit(30)->get() as $run)
            <details class="mt-2"><summary>#{{ $run->id }} {{ $run->entity }} {{ $run->mode }} · {{ $run->status }} {{ $run->error }} · {{ $run->started }} → {{ $run->finished }} · {{ $run->retries }} retries</summary>
                @foreach (DB::table('qbo_entries')->where('run_id',$run->id)->where(fn($q)=>$q->where('review',true)->orWhere('result','failed'))->limit(100)->get() as $row)
                    <p>ID {{ $row->remote }} · {{ $row->result }} {{ $row->error }} · {{ $row->attempts }} attempts</p>
                @endforeach
            </details>
        @endforeach
    </details>
</section>
