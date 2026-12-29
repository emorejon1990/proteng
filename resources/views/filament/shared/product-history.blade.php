<div class="overflow-y-auto text-sm" style="max-height: 60vh; overflow-wrap: anywhere" tabindex="0" role="region" aria-label="Product history">
    @if ($events->doesntContain(fn ($event) => filled($event->description)))
        <p class="mb-3 text-gray-500">No descriptions are available for this product.</p>
    @endif

    <ul class="list-disc space-y-3 ps-5">
        @foreach ($events as $event)
            <li>
                <strong>{{ \Illuminate\Support\Carbon::parse($event->date)->format('d/m/Y') }} — {{ $event->process }}:</strong>
                <span class="whitespace-pre-wrap">{{ filled($event->description) ? $event->description : 'No description provided.' }}</span>
            </li>
        @endforeach
    </ul>
</div>
