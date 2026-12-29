<?php

namespace App\Services;

use App\Http\Controllers\WorkOrderController;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Installation;
use App\Models\InvoiceEvent;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallationService
{
    public function create(array $data, bool $cloneSteps = true): Installation
    {
        return DB::transaction(function () use ($data, $cloneSteps) {
            $equipment = Equipment::whereKey($data['equipment_id'])->lockForUpdate()->firstOrFail();
            $this->validateEquipment($equipment, (int) $data['customer_id']);
            if (array_key_exists('customer_id', $equipment->getAttributes())) {
                $data['customer_quickbooks_id'] = $equipment->owner->quickbooks_id;
            }
            $ids = $this->workerIds($data);
            unset($data['worker_ids']);
            $data['worker_user_id'] = $ids[0];
            $installation = Installation::create([
                ...$data,
                'customer_quickbooks_id' => $data['customer_quickbooks_id']
                    ?? optional(Customer::find($data['customer_id']))->quickbooks_id,
            ]);
            $installation->workers()->sync($ids);
            $this->ensureWorkOrder($installation);
            $this->syncAssignment($installation);
            if ($cloneSteps) {
                $this->cloneTemplateSteps($installation);
            }

            return $installation->refresh();
        });
    }

    private function workerIds(array $data): array
    {
        $ids = array_key_exists('worker_ids', $data) ? $data['worker_ids'] : [$data['worker_user_id'] ?? null];
        $error = ValidationException::withMessages(['data.worker_ids' => 'Select one or more distinct authorized workers.']);
        if (! is_array($ids) || ! $ids || ! array_is_list($ids)) {
            throw $error;
        }
        foreach ($ids as $id) {
            if ((! is_int($id) && ! is_string($id)) || ! filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw $error;
            }
        }
        $ids = array_map('intval', $ids);
        if (User::installationWorkers()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->count() !== count($ids)) {
            throw $error;
        }

        return $ids;
    }

    public function updateTeam(Installation $record, array $ids, array $expected): Installation
    {
        return DB::transaction(function () use ($record, $ids, $expected) {
            $locked = Installation::whereKey($record->id)->lockForUpdate()->firstOrFail();
            $current = $locked->workers()->orderBy('users.id')->lockForUpdate()->pluck('users.id')->all();
            sort($expected);
            if ($current !== $expected) {
                throw ValidationException::withMessages(['data.worker_ids' => 'The team changed. Reload before saving.']);
            }
            $ids = $this->workerIds(['worker_ids' => $ids]);
            if (! in_array((int) $locked->worker_user_id, $ids, true)) {
                $locked->update(['worker_user_id' => $ids[0]]);
            }
            // Use the locked set, not a second non-locking read under MySQL REPEATABLE READ.
            $locked->workers()->detach(array_diff($current, $ids));
            $locked->workers()->attach(array_diff($ids, $current));

            return $locked;
        });
    }

    public function validateEquipment(Equipment $equipment, int $customerId): void
    {
        if (array_key_exists('customer_id', $equipment->getAttributes())) {
            if (! $equipment->customer_id) {
                throw ValidationException::withMessages(['data.equipment_id' => 'Assign an owner to this equipment before creating an installation.']);
            }
            if ((int) $equipment->customer_id !== $customerId) {
                throw ValidationException::withMessages(['data.customer_id' => 'Select the current owner of this equipment.']);
            }
            $model = $equipment->catalogModelForDisplay();
            if (! $model || $model->guide_needs_review) {
                throw ValidationException::withMessages(['data.equipment_id' => 'Review the equipment model and its installation guide before creating an installation.']);
            }
            if (! $model->templateSteps()->exists()) {
                throw ValidationException::withMessages(['data.equipment_id' => 'Configure at least one installation step for this model.']);
            }
        }
    }

    /** Called explicitly on new installations only; never backfills historical records. */
    public function ensureWorkOrder(Installation $installation): WorkOrder
    {
        return DB::transaction(function () use ($installation) {
            $locked = Installation::whereKey($installation->id)->lockForUpdate()->firstOrFail();
            if ($locked->work_order_id) {
                $order = WorkOrder::findOrFail($locked->work_order_id);
                if (! $order->isInstallationOrder() || (string) $order->customer_quickbooks_id !== (string) $locked->customer_quickbooks_id) {
                    throw ValidationException::withMessages(['workOrder' => 'The linked Installation Work Order requires review.']);
                }
                $installation->setAttribute('work_order_id', $order->id);

                return $order;
            }
            $catalog = app(ProductionCatalog::class);
            $type = $catalog->id('installation_type');
            // Same type lock used by Invoice classification, so WI names cannot race.
            DB::table('wo_type')->where('id', $type)->lockForUpdate()->first();
            $order = WorkOrder::create(['type_id' => $type, 'status_id' => $catalog->id('new_order_status'),
                'customer_quickbooks_id' => $locked->customer_quickbooks_id,
                'name' => WorkOrderController::WOname('WI'), 'date' => now()]);
            $locked->update(['work_order_id' => $order->id]);
            $installation->setAttribute('work_order_id', $order->id);
            InvoiceEvent::create(['event' => 'Installation WorkOrder Created', 'work_order_id' => $order->id,
                'installation_id' => $locked->id, 'user_id' => auth()->id()]);

            return $order;
        });
    }

    public function syncAssignment(Installation $installation): void
    {
        $installation->assignment()->updateOrCreate(
            ['installation_id' => $installation->id],
            [
                'customer_id' => $installation->customer_id,
                'equipment_id' => $installation->equipment_id,
            ]
        );
    }

    public function cloneTemplateSteps(Installation $installation): void
    {
        $installation->steps()->delete();
        $installation->steps()->createMany($this->templateStepData($installation->equipment));
    }

    public function templateStepData(Equipment $equipment): array
    {
        return $equipment->templateStepsForNewInstallation()->get()
            ->map(fn ($template) => [
                'title' => $template->title,
                'description' => $template->description,
                'sort_order' => $template->sort_order,
                'is_required' => $template->is_required,
                'img' => $template->img,
                'is_done' => false,
                'done_at' => null,
                'notes' => null,
            ])->all();
    }
}
