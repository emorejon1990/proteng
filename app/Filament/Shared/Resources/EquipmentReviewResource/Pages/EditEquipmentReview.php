<?php

namespace App\Filament\Shared\Resources\EquipmentReviewResource\Pages;

use App\Filament\Shared\Resources\EquipmentReviewResource;
use App\Services\EquipmentReviewService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditEquipmentReview extends EditRecord
{
    use HasReviewInvoiceActions;

    protected static string $resource = EquipmentReviewResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return EquipmentReviewResource::fillReview($this->record, $data);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->record = app(EquipmentReviewService::class)->save(auth()->user(), $record, $data);
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->label('Save draft');
    }

    protected function getHeaderActions(): array
    {
        return [...$this->reviewInvoiceActions(), Action::make('closeReview')->label('Complete review')
            ->requiresConfirmation()->action(function (Action $action) {
                try {
                    app(EquipmentReviewService::class)->save(auth()->user(), $this->record, $this->form->getState(), close: true);
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();
                }
                $this->redirect(EquipmentReviewResource::getUrl('view', ['record' => $this->record]));
            })];
    }
}
