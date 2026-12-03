<?php

namespace App\Filament\Shared\Resources\EquipmentReviewResource\Pages;

use App\Filament\Shared\Resources\EquipmentReviewResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListEquipmentReviews extends ListRecords
{
    protected static string $resource = EquipmentReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
