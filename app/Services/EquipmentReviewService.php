<?php

namespace App\Services;

use App\Models\Equipment;
use App\Models\EquipmentReview;
use App\Models\InstalledProduct;
use App\Models\Invoice;
use App\Models\Products;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EquipmentReviewService
{
    public const PRODUCT = [
        'content' => 'Content indicator', 'physical' => 'Physical condition', 'mounting' => 'Mounting points',
        'zip_ties' => 'Zip ties', 'p_clamps' => 'P-clamps',
    ];

    public const ELECTRICAL = [
        'wiring' => 'Wiring and connections', 'battery' => 'Battery', 'light' => 'Indicator light',
        'sound' => 'Sound', 'button' => 'Physical test button',
    ];

    public function __construct(private ProductionCatalog $catalog, private DistributionSelectionService $distribution) {}

    public function start(User $actor, array $input): EquipmentReview
    {
        Gate::forUser($actor)->authorize('create', EquipmentReview::class);
        $data = Validator::make($input, [
            'equipment_id' => 'required|integer|min:1', 'customer_id' => 'required|integer|min:1',
            'visited_on' => 'required|date_format:Y-m-d', 'invoice_id' => 'nullable|integer|min:1',
        ])->validate();

        return DB::transaction(function () use ($actor, $data) {
            $equipment = Equipment::whereKey($data['equipment_id'])->lockForUpdate()->firstOrFail();
            if ((int) $equipment->customer_id !== (int) $data['customer_id']) {
                $this->fail('equipment_id', 'Select equipment owned by this customer.');
            }
            if (EquipmentReview::where('equipment_id', $equipment->id)->whereNull('closed_at')->lockForUpdate()->first()) {
                $this->fail('equipment_id', 'An open review already exists for this equipment.');
            }

            $invoice = $this->invoice($actor, $data['invoice_id'] ?? null, $data['customer_id']);
            $installed = $equipment->installedProducts()->whereNull('removed_at')->with('product.asset')->lockForUpdate()->get();
            if ($installed->isEmpty()) {
                $this->fail('equipment_id', 'This equipment has no active installed products to review.');
            }
            $review = EquipmentReview::create(Arr::except($data, 'invoice_id') + [
                'invoice_id' => $invoice, 'technician_id' => $actor->id,
                'equipment_label' => mb_substr($equipment->selectionLabel(), 0, 255),
            ]);
            foreach ($installed as $record) {
                $review->items()->create([
                    'installed_product_id' => $record->id,
                    'serial' => $record->serial_number ?: ($record->product->serial ?: 'Unavailable'),
                    'product_model' => $record->product->asset?->name ?? 'Unavailable',
                    'installed_on' => $record->installed_at,
                ]);
            }

            return $review;
        }, 3);
    }

    public function save(User $actor, EquipmentReview $review, array $input, bool $close = false): EquipmentReview
    {
        return DB::transaction(function () use ($actor, $review, $input, $close) {
            $locked = EquipmentReview::whereKey($review->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $locked);
            $data = Validator::make($input, [
                'electrical_present' => 'nullable|boolean', 'sound_present' => 'nullable|boolean',
                'notes' => 'nullable|string|max:10000', 'items' => 'sometimes|array', 'electrical_findings' => 'nullable|array',
            ])->validate();

            $locked->fill(Arr::only($data, ['electrical_present', 'sound_present', 'notes']));
            $applicable = $locked->electrical_present ? self::ELECTRICAL : [];
            if (! $locked->sound_present) {
                unset($applicable['sound']);
            }
            if (! $locked->electrical_present) {
                $locked->sound_present = null;
            }
            $locked->electrical_findings = $this->findings($locked, $data['electrical_findings'] ?? $locked->electrical_findings ?? [], $applicable);
            $items = $locked->items()->get()->keyBy('id');
            foreach ($data['items'] ?? [] as $id => $findings) {
                if (! $items->has($id) || ! is_array($findings)) {
                    $this->fail('items', 'Invalid review item.');
                }
                $findings = $this->findings($locked, $findings, self::PRODUCT);
                if ($items[$id]->removal_confirmed_at && ! $this->hasDefect($findings)) {
                    $this->fail('items', 'Keep the detected defect in the findings for a replaced serial.');
                }
                $items[$id]->update(['findings' => $findings]);
            }
            if ($close) {
                if ($locked->electrical_present === null || ($locked->electrical_present && $locked->sound_present === null)
                    || ! self::complete($locked->electrical_findings, $applicable)
                    || $items->contains(fn ($item) => ! self::complete($item->findings ?? [], self::PRODUCT))) {
                    $this->fail('items', 'Complete every product and applicable electrical check before closing.');
                }
                $locked->closed_at = now();
                $locked->closed_by = $actor->id;
            }
            $locked->save();

            return $locked;
        }, 3);
    }

    public function linkInvoice(User $actor, EquipmentReview $review, int $invoiceId): void
    {
        DB::transaction(function () use ($actor, $review, $invoiceId) {
            $locked = EquipmentReview::whereKey($review->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('view', $locked);
            if ($invoiceId < 1) {
                $this->fail('invoice_id', 'Select a local invoice.');
            }
            $invoice = $this->invoice($actor, $invoiceId, $locked->customer_id);
            if ($locked->invoice_id && (int) $locked->invoice_id !== $invoiceId) {
                $this->fail('invoice_id', 'This review already has a linked invoice.');
            }
            $locked->update(['invoice_id' => $invoice]);
        }, 3);
    }

    public function replace(User $actor, EquipmentReview $review, int $itemId, string $serial, string $reason, bool $confirmed = false): void
    {
        $serial = strtoupper(trim($serial));
        Validator::make(compact('serial', 'reason', 'confirmed'), [
            'serial' => 'required|max:255', 'reason' => 'required|max:2000', 'confirmed' => 'accepted',
        ])->validate();
        DB::transaction(function () use ($actor, $review, $itemId, $serial, $reason) {
            $equipment = Equipment::whereKey($review->equipment_id)->lockForUpdate()->firstOrFail();
            $locked = EquipmentReview::whereKey($review->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('update', $locked);
            $item = $locked->items()->findOrFail($itemId);
            if ($item->replacement_installed_product_id && $item->replacement_serial === $serial) {
                return;
            }
            if ($item->replacement_installed_product_id || (int) $equipment->customer_id !== (int) $locked->customer_id) {
                $this->fail('serial', 'Replacement already recorded or equipment ownership has changed.');
            }
            if (! $this->hasDefect($item->findings ?? [])) {
                $this->fail('serial', 'Save a defect in THIA content or physical condition before replacing the serial.');
            }

            $old = InstalledProduct::whereKey($item->installed_product_id)->lockForUpdate()->firstOrFail();
            $previous = Products::whereKey($old->product_id)->lockForUpdate()->firstOrFail();
            $replacement = $this->distribution->available()->where('serial', $serial)->lockForUpdate()->first();
            $installedLocation = $this->catalog->id('installed_location');
            $installedStatus = $this->catalog->id('installed_product_status');
            if ($old->removed_at || (int) $old->equipment_id !== (int) $equipment->id
                || (int) $previous->location_id !== $installedLocation || (int) $previous->status_id !== $installedStatus
                || strcasecmp($previous->serial ?? '', $item->serial) !== 0
                || ! $replacement || (int) $replacement->asset_id !== (int) $previous->asset_id
                || $replacement->installedProducts()->lockForUpdate()->first()) {
                $this->fail('serial', 'The original serial must be installed and the replacement must be eligible Stock of the same model.');
            }

            $new = InstalledProduct::withoutEvents(fn () => InstalledProduct::create([
                'equipment_id' => $equipment->id, 'customer_id' => $locked->customer_id,
                'product_id' => $replacement->id, 'serial_number' => $replacement->serial,
                'registered_by' => $actor->id, 'installed_at' => now()->toDateString(),
                'origin_installation_id' => $old->origin_installation_id ?? $old->installation_id,
            ]));
            $removedAt = now();
            $old->forceFill(['removed_at' => $removedAt])->saveQuietly();
            $replacement->update(['location_id' => $installedLocation, 'status_id' => $installedStatus]);
            $previous->update(['location_id' => $this->catalog->id('field_return_location'),
                'status_id' => $this->catalog->id('in_process_product_status'), 'work_order_id' => null]);
            $item->update(['replacement_installed_product_id' => $new->id, 'replacement_serial' => $replacement->serial,
                'replacement_reason' => $reason, 'replaced_at' => $removedAt, 'removal_confirmed_at' => $removedAt,
                'replaced_by' => $actor->id]);
            $metadata = ['equipment_review_id' => $locked->id, 'old_serial' => $item->serial, 'new_serial' => $replacement->serial,
                'origin_installation_id' => $new->origin_installation_id, 'removal_confirmed' => true];
            $description = 'THIA serial '.$item->serial.' replaced by '.$replacement->serial.'. '.$reason;
            $previous->history()->create(['process' => 'Field removal pending office receipt', 'location' => 'Field Return',
                'date' => now(), 'user_id' => $actor->id, 'description' => $description, 'metadata' => $metadata]);
            $replacement->history()->create(['process' => 'Installed during equipment review', 'location' => 'Installed',
                'date' => now(), 'user_id' => $actor->id, 'description' => $description, 'metadata' => $metadata]);
        }, 3);
    }

    public function receive(User $actor, EquipmentReview $review, int $itemId): void
    {
        Gate::forUser($actor)->authorize('supervise', EquipmentReview::class);

        DB::transaction(function () use ($actor, $review, $itemId) {
            $locked = EquipmentReview::whereKey($review->id)->lockForUpdate()->firstOrFail();
            $item = $locked->items()->findOrFail($itemId);
            if ($item->received_at) {
                return;
            }
            if (! $item->replaced_at) {
                $this->fail('items', 'This serial has no recorded field removal.');
            }
            $removed = InstalledProduct::findOrFail($item->installed_product_id);
            $product = Products::whereKey($removed->product_id)->lockForUpdate()->firstOrFail();
            $reviewLocation = $this->catalog->id('review_location');
            if (! $removed->removed_at || strcasecmp($product->serial ?? '', $item->serial) !== 0
                || (int) $product->status_id !== $this->catalog->id('in_process_product_status')
                || ! in_array((int) $product->location_id, [$this->catalog->id('field_return_location'), $reviewLocation], true)
                || $product->work_order_id !== null) {
                $this->fail('items', 'Inventory must be reviewed before this serial can be received.');
            }
            $product->update(['location_id' => $reviewLocation]);
            $item->update(['received_at' => now(), 'received_by' => $actor->id]);
            $product->history()->create(['process' => 'Office receipt confirmed', 'location' => 'Review',
                'date' => now(), 'user_id' => $actor->id, 'description' => 'Physical receipt of '.$item->serial.' confirmed.',
                'metadata' => ['equipment_review_id' => $locked->id, 'equipment_review_item_id' => $item->id, 'serial' => $item->serial]]);
        }, 3);
    }

    private function hasDefect(array $findings): bool
    {
        return in_array('defect', array_column(Arr::only($findings, ['content', 'physical']), 'found'), true);
    }

    public static function complete(array $findings, array $checks): bool
    {
        foreach (array_keys($checks) as $key) {
            $check = $findings[$key] ?? [];
            if (empty($check['found']) || empty($check['final'])
                || (($check['found'] === 'defect' || $check['final'] !== $check['found']) && blank($check['notes'] ?? null))
                || ($check['final'] !== $check['found'] && blank($check['action'] ?? null))) {
                return false;
            }
        }

        return true;
    }

    private function findings(EquipmentReview $review, array $data, array $checks): array
    {
        $findings = Validator::make(['checks' => Arr::only($data, array_keys($checks))], [
            'checks.*' => 'array:found,final,action,notes,photos',
            'checks.*.found' => 'nullable|in:pass,defect,na', 'checks.*.final' => 'nullable|in:pass,defect,na',
            'checks.*.action' => 'nullable|string|max:2000', 'checks.*.notes' => 'nullable|string|max:4000',
            'checks.*.photos' => 'nullable|array|max:5', 'checks.*.photos.*' => 'string|max:255',
        ])->validate()['checks'] ?? [];
        foreach ($findings as $key => $check) {
            if (! in_array($key, ['zip_ties', 'p_clamps'], true) && in_array('na', [$check['found'] ?? null, $check['final'] ?? null], true)) {
                $this->fail('items', 'Record a physical result for every applicable check.');
            }
            foreach ($check['photos'] ?? [] as $path) {
                if (! preg_match('~^equipment-reviews/'.$review->id.'/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)$~iD', $path)
                    || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
                    $this->fail('items', 'The photo does not belong to this review.');
                }
            }
        }

        return $findings;
    }

    private function invoice(User $actor, ?int $id, int $customerId): ?int
    {
        if (! $id) {
            return null;
        }
        $invoice = Invoice::whereKey($id)->where('customer_id', $customerId)->whereNotNull('realm_id')->first();
        if (! $invoice || ! Gate::forUser($actor)->allows('view', $invoice)) {
            $this->fail('invoice_id', 'Select an authorized invoice for the review customer.');
        }

        return $invoice->id;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages(['data.'.$field => $message]);
    }
}
