@php
    abort_unless(\App\Filament\Admin\Pages\QuickBooksSync::canAccess(), 403);
    $monitor = app(\App\Services\QboMonitor::class);
    $summary = $monitor->snapshot($historyPage, $selectedRun, $detailPage);
    $labels = ['Customer' => 'Customers', 'Item' => 'Products', 'Invoice' => 'Invoices'];
    $states = ['pending' => 'Queued', 'running' => 'In progress', 'completed' => 'Completed', 'partial' => 'Partially complete', 'failed' => 'Failed'];
    $modes = ['full' => 'Reconciliation', 'cdc' => 'Changes', 'single' => 'Individual record'];
@endphp
<div wire:poll.15s class="space-y-6">
    <x-filament::section heading="Integration health" description="All dates and times are UTC. Status refreshes every 15 seconds.">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($summary['health'] as [$name, $value, $tone])
                <div class="space-y-2">
                    <div class="text-sm text-gray-500">{{ $name }}</div>
                    <div class="flex"><x-filament::badge :color="$tone">{{ $value }}</x-filament::badge></div>
                </div>
            @endforeach
        </div>
        <div class="mt-6 grid gap-4 border-t pt-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach (['Last success' => $summary['success'] ?? 'Never', 'Next scheduled run' => $summary['nextRun'], 'Jobs in queue' => $summary['depth'] ?? 'Unknown', 'Active errors' => $summary['errors']] as $key => $value)
                <div><div class="text-sm text-gray-500">{{ $key }}</div><strong>{{ $value }}</strong></div>
            @endforeach
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2">
            <strong>{{ $summary['active']->count() }} active runs</strong>
            @foreach($summary['active'] as $task)
                <x-filament::badge color="warning">{{ $labels[$task->entity] }} · {{ $task->error ? 'Waiting to retry' : $states[$task->status] }}</x-filament::badge>
            @endforeach
            @if($summary['stalled'])
                <x-filament::badge color="danger">No progress for five minutes. Check the queue worker.</x-filament::badge>
            @endif
        </div>
    </x-filament::section>

    <div class="grid gap-4 lg:grid-cols-3">
        @foreach ($summary['cards'] as $entity => $card)
            @php
                $current = $card['current'];
                $counts = $card['counts'];
                $metrics = ['identified'=>'Identified','created'=>'Created','updated'=>'Updated','unchanged'=>'Unchanged','pending'=>'Pending','failed'=>'Failed'];
                if ($entity === 'Invoice') {
                    $metrics += ['synced'=>'Synchronized','excluded'=>'Excluded','review'=>'Awaiting review','conflict'=>'Operational conflicts'];
                } else {
                    $metrics += ['excluded'=>'Excluded','review'=>'Awaiting review'];
                }
            @endphp
            <x-filament::section :heading="$card['label']">
                <div class="flex items-center justify-between gap-2">
                    <x-filament::badge :color="$card['tone']">{{ $current ? $states[$current->status] : 'No runs yet' }}</x-filament::badge>
                    @if($current)<span class="text-sm">#{{ $current->id }} · {{ $modes[$current->mode] }}</span>@endif
                </div>
                <dl class="mt-4 space-y-2 text-sm">
                    @foreach (['Last start' => $current?->started ?? '—', 'Last success' => $card['last']?->finished ?? '—', 'Checkpoint' => $card['last']?->started ?? '—', 'Next' => $card['next'] ?? ($current?->active ? 'After this run' : 'Manual only')] as $key => $value)
                        <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ $key }}</dt><dd>{{ $value }}</dd></div>
                    @endforeach
                    @if ($current?->finished && $current->started)
                        <div class="flex justify-between"><dt>Duration</dt><dd>{{ (int) now()->parse($current->started)->diffInSeconds($current->finished) }} s</dd></div>
                    @endif
                    @foreach ($metrics as $key => $title)
                        <div class="flex justify-between gap-2"><dt>{{ $title }}</dt><dd class="font-semibold">{{ $counts[$key] }}</dd></div>
                    @endforeach
                </dl>
                @if($current?->error)
                    <p class="mt-3 text-sm">{{ $monitor::explain($current->error) }}</p>
                    @if($current->active)<p class="text-sm">Next retry {{ $current->due }}</p>@endif
                @endif
                @if($current)
                    <x-filament::link class="mt-4" wire:click="inspectRun({{ $current->id }})">View errors and reviews</x-filament::link>
                @endif
            </x-filament::section>
        @endforeach
    </div>
    <x-filament::section heading="Open invoice reviews" description="These totals include earlier runs. A successful accounting sync does not authorize physical operations.">
        <div class="flex flex-wrap gap-3">
            @foreach (['requires_review' => 'Awaiting review', 'sync_conflict' => 'Conflicts with linked operations'] as $key => $title)
                <x-filament::badge :color="($summary['open'][$key] ?? 0) ? 'warning' : 'gray'">{{ $title }} · {{ $summary['open'][$key] ?? 0 }}</x-filament::badge>
            @endforeach
        </div>
    </x-filament::section>

    @if ($detail = $summary['detail'])
        <x-filament::section heading="Run #{{ $detail->id }} · {{ $labels[$detail->entity] }}">
            <h3 class="font-semibold">Accounting errors and retries</h3>
            @forelse ($summary['incidents'] as $event)
                <p class="mt-2 text-sm">{{ $event->occurred }} · {{ $event->remote ? 'ID '.$event->remote : 'Run' }} · {{ $monitor::explain($event->reason) }} {{ $event->retry_at ? 'Retry scheduled for '.$event->retry_at : '' }}</p>
            @empty
                <p class="text-sm">No incidents on this page.</p>
            @endforelse
            <h3 class="mt-4 font-semibold">Record outcomes and operational review</h3>
            @forelse ($summary['issues'] as $issue)
                <p class="mt-2 text-sm">ID {{ $issue->remote }} · {{ ucfirst($issue->result) }} · {{ $monitor::explain($issue->error ?? $issue->operation ?? $issue->result) }}
                    @if(in_array($issue->result,['deleted','missing'])) {{ $monitor::explain($issue->result) }} @endif
                </p>
            @empty
                <p class="text-sm">No records to review on this page.</p>
            @endforelse
            <div class="mt-4 flex gap-4">
                @if($detailPage > 1)<x-filament::link wire:click="$set('detailPage', {{ $detailPage - 1 }})">Previous details</x-filament::link>@endif
                @if($summary['issues']->hasMorePages() || $summary['incidents']->hasMorePages())<x-filament::link wire:click="$set('detailPage', {{ $detailPage + 1 }})">More details</x-filament::link>@endif
                <x-filament::link wire:click="$set('selectedRun', null)">Close details</x-filament::link>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Run history">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr>@foreach(['Run','Source','Status','Start','Finish','Retries','Details'] as $header)<th class="px-2 py-3">{{ $header }}</th>@endforeach</tr></thead>
                <tbody>
                @forelse ($summary['history'] as $run)
                    <tr class="border-t" wire:key="qbo-history-{{ $run->id }}">
                        <td class="px-2 py-3">#{{ $run->id }} {{ $labels[$run->entity] }}</td>
                        <td>{{ $run->automatic ? 'Automatic' : 'Manual' }} · {{ $modes[$run->mode] }}</td>
                        <td>{{ $states[$run->status] }}</td><td>{{ $run->started ?? '—' }}</td><td>{{ $run->finished ?? '—' }}</td><td>{{ $run->retries }}</td>
                        <td><x-filament::link wire:click="inspectRun({{ $run->id }})">Inspect</x-filament::link></td>
                    </tr>
                @empty
                    <tr><td colspan="7">No synchronization history yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4 flex gap-4">
            @if($historyPage > 1)<x-filament::link wire:click="$set('historyPage', {{ $historyPage - 1 }})">Newer runs</x-filament::link>@endif
            @if($summary['history']->hasMorePages())<x-filament::link wire:click="$set('historyPage', {{ $historyPage + 1 }})">Older runs</x-filament::link>@endif
        </div>
    </x-filament::section>
</div>
