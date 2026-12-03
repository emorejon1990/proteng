<?php

namespace App\Filament\Shared\Resources\EquipmentReviewResource\Pages;

use App\Filament\Shared\Resources\EquipmentReviewResource;
use Filament\Resources\Pages\ViewRecord;

class ViewEquipmentReview extends ViewRecord
{
    use HasReviewInvoiceActions;

    protected static string $resource = EquipmentReviewResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return EquipmentReviewResource::fillReview($this->record, $data);
    }

    protected function getHeaderActions(): array
    {
        return $this->reviewInvoiceActions();
    }
}
