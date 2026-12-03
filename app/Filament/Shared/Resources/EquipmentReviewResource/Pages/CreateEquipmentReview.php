<?php

namespace App\Filament\Shared\Resources\EquipmentReviewResource\Pages;

use App\Filament\Shared\Resources\EquipmentReviewResource;
use App\Services\EquipmentReviewService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateEquipmentReview extends CreateRecord
{
    protected static string $resource = EquipmentReviewResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(EquipmentReviewService::class)->start(auth()->user(), $data);
    }

    protected function getRedirectUrl(): string
    {
        return EquipmentReviewResource::getUrl('edit', ['record' => $this->record]);
    }
}
