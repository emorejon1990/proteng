<?php

use App\Services\QboEngine;
use Tests\TestCase;

uses(TestCase::class);

it('aligns normal polling to cron minutes without rounding the checkpoint', function (string $entity, int $minutes, string $expected) {
    config(["qbo.minutes.$entity" => $minutes, 'qbo.full_days' => 7]);
    $run = (object) ['status' => 'completed', 'started' => '2026-12-28 19:29:05'];
    $due = app(QboEngine::class)->nextDue($entity, $run, $run);
    expect($due->toDateTimeString())->toBe($expected)
        ->and($run->started)->toBe('2026-12-28 19:29:05');
})->with([
    ['Invoice', 5, '2026-12-28 19:34:00'],
    ['Customer', 30, '2026-12-28 19:59:00'],
    ['Item', 30, '2026-12-28 19:59:00'],
]);

it('keeps the full retry delay for failed reads', function () {
    config(['qbo.minutes.Invoice' => 5]);
    $run = (object) ['status' => 'failed', 'error' => 'timeout', 'finished' => '2026-12-28 19:29:47'];
    expect(app(QboEngine::class)->nextDue('Invoice', $run, null)->toDateTimeString())->toBe('2026-12-28 19:59:47');
});
