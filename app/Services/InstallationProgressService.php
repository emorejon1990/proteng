<?php

namespace App\Services;

use App\Models\Installation;
use App\Models\InstallationStep;
use App\Models\InvoiceEvent;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallationProgressService
{
    public function startIfNeeded(Installation $installation, bool $asWorker = false): void
    {
        DB::transaction(function () use ($installation, $asWorker) {
            [$locked, $order] = $this->lockRecords($installation);
            if ($asWorker) {
                abort_unless($locked->hasWorker(auth()->user(), true), 403);
            }
            if (! in_array($locked->status, ['draft', 'scheduled', 'in_progress'], true)) {
                return;
            }
            if ($order) {
                $catalog = app(ProductionCatalog::class);
                if (! in_array((int) $order->status_id, [$catalog->id('new_order_status'), $catalog->id('in_process_status')], true)) {
                    throw ValidationException::withMessages(['workOrder' => 'This Installation Work Order cannot be started.']);
                }
                $this->moveOrder($locked, $order, $catalog->id('in_process_status'), 'Installation WorkOrder Started');
            }
            if ($locked->status !== 'in_progress') {
                $locked->update(['status' => 'in_progress']);
            }
            $installation->refresh();
        }, 3);
    }

    public function markStep(InstallationStep $step, bool $isDone, ?string $notes = null, ?array $snapshot = null): void
    {
        DB::transaction(function () use ($step, $isDone, $notes, $snapshot) {
            [$installation] = $this->lockRecords($step->installation);
            $actor = auth()->user();
            abort_unless($actor && (($snapshot === null && $actor->can('update', $installation))
                || $installation->hasWorker($actor, true)), 403);
            $current = $installation->steps()->whereKey($step->id)->lockForUpdate()->firstOrFail();
            if ($current->is_done === $isDone && $current->notes === $notes) {
                return;
            }
            $expected = $snapshot ?? $step->toArray();
            if ($installation->status !== 'in_progress' || $current->is_done !== $expected['is_done']
                || $current->notes !== $expected['notes']) {
                throw ValidationException::withMessages(['currentStepNotes' => 'Progress changed. Reload before saving.']);
            }
            $current->update([
                'is_done' => $isDone,
                'done_at' => $isDone ? ($current->done_at ?? Carbon::now()) : null,
                'notes' => $notes,
            ]);
        }, 3);
    }

    public function completeIfAllDone(Installation $installation, bool $asWorker = false): bool
    {
        return DB::transaction(function () use ($installation, $asWorker) {
            [$locked, $order] = $this->lockRecords($installation);
            if ($asWorker) {
                abort_unless($locked->hasWorker(auth()->user(), true), 403);
            }
            if ($locked->status === 'canceled' || ($asWorker && ! in_array($locked->status, ['in_progress', 'completed'], true))) {
                return false;
            }
            if ($locked->steps()->where('is_done', false)->lockForUpdate()->first()) {
                return false;
            }
            if ($order) {
                $catalog = app(ProductionCatalog::class);
                if (! in_array((int) $order->status_id, [$catalog->id('new_order_status'), $catalog->id('in_process_status'), $catalog->id('ready_order_status')], true)) {
                    throw ValidationException::withMessages(['workOrder' => 'This Installation Work Order cannot be completed.']);
                }
                $this->moveOrder($locked, $order, $catalog->id('ready_order_status'), 'Installation WorkOrder Completed');
            }
            if ($locked->status !== 'completed' || $locked->performed_at === null) {
                $locked->update(['status' => 'completed', 'performed_at' => $locked->performed_at ?? Carbon::now()]);
            }
            $installation->refresh();

            return true;
        }, 3);
    }

    /** @return array{Installation, WorkOrder|null} Call inside a transaction. */
    public function lockRecords(Installation $installation): array
    {
        $current = Installation::findOrFail($installation->id);
        $order = $current->work_order_id ? WorkOrder::whereKey($current->work_order_id)->lockForUpdate()->firstOrFail() : null;
        $locked = Installation::whereKey($installation->id)->lockForUpdate()->firstOrFail();
        if ($locked->work_order_id !== $current->work_order_id || ($order && ! $order->isInstallationOrder())) {
            throw ValidationException::withMessages(['workOrder' => 'The Installation Work Order requires review.']);
        }

        return [$locked, $order];
    }

    private function moveOrder(Installation $installation, WorkOrder $order, int $status, string $event): void
    {
        if ((int) $order->status_id === $status) {
            return;
        }
        $order->update(['status_id' => $status]);
        InvoiceEvent::create(['event' => $event, 'installation_id' => $installation->id,
            'work_order_id' => $order->id, 'user_id' => auth()->id()]);
    }
}
