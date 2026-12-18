<?php

namespace App\Jobs;

use App\Services\QboEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class QboBatch implements ShouldQueue
{
    use Queueable;

    public int $timeout = 70;

    public int $tries = 6;

    public function __construct(public int $run) {}

    public function backoff(): array
    {
        return [10, 20, 40, 80, 120];
    }

    public function handle(QboEngine $engine): void
    {
        Cache::put('qbo.worker', now()->toIso8601String(), 86400);
        $engine->step($this->run);
    }
}
