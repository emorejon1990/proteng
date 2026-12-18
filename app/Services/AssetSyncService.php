<?php

namespace App\Services;

use App\Models\Asset;

class AssetSyncService
{
    public function __construct(private QuickBooksReadGateway $gateway) {}

    public function sync(): void
    {
        app(QuickBooksSyncLock::class)->run(fn () => $this->syncLocked());
    }

    private function syncLocked(): void
    {
        for ($position = 1; ; $position += 100) {
            $page = $this->gateway->page('Item', $position);
            foreach ($page as $item) {
                $this->import($item);
            }
            if (count($page) < 100) {
                break;
            }
        }
    }

    public function import(array $item): ?Asset
    {
        // Preserve legacy auto-import only for validated inventory goods.
        if (($item['Type'] ?? null) !== 'Inventory' || empty($item['Id'])) {
            return null;
        }
        $asset = Asset::where('quickbooks_id', (string) $item['Id'])->first();
        if (! $asset) {
            $asset = new Asset;
            $asset->weight = 0;
            $asset->weight_tolerance = 0;
        }
        $asset->quickbooks_id = (string) $item['Id'];
        $asset->quickbooks_item_type = $item['Type'];
        $asset->quickbooks_active = (int) filter_var($item['Active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $asset->name = $item['Name'] ?? $item['FullyQualifiedName'] ?? 'Product';
        $asset->description = $item['Description'] ?? $asset->description;
        app(QuickBooksSyncLock::class)->assertOwned();
        if ($asset->isDirty()) {
            $asset->save();
        }
        return $asset;
    }
}
