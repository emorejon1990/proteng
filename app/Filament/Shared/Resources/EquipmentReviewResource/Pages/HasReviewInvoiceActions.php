<?php

namespace App\Filament\Shared\Resources\EquipmentReviewResource\Pages;

use App\Filament\Shared\Resources\EquipmentReviewResource;
use App\Models\Invoice;
use App\Models\EquipmentReview;
use App\Services\EquipmentReviewService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

trait HasReviewInvoiceActions
{
    protected function reviewInvoiceActions(): array
    {
        return [
            Action::make('confirmReceipt')->label('Confirm office receipt')
                ->visible(fn () => Gate::allows('supervise', EquipmentReview::class)
                    && $this->record->items()->whereNotNull('replaced_at')->whereNull('received_at')->exists())
                ->form([Select::make('item_id')->label('Physically received serial')->required()->searchable()
                    ->options(fn () => $this->record->items()->whereNotNull('replaced_at')->whereNull('received_at')->pluck('serial', 'id'))])
                ->action(function (array $data, Action $action) {
                    try {
                        app(EquipmentReviewService::class)->receive(auth()->user(), $this->record, (int) $data['item_id']);
                    } catch (ValidationException $exception) {
                        Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                    $this->record->refresh();
                }),
            Action::make('invoice')->label('Open linked invoice PDF')
                ->visible(fn () => $this->record->invoice && Gate::allows('view', $this->record->invoice))
                ->url(fn () => $this->record->invoice ? route('invoices.local-pdf', $this->record->invoice) : null),
            Action::make('linkInvoice')->label('Link invoice')
                ->visible(fn () => ! $this->record->invoice_id && Gate::allows('viewAny', Invoice::class))
                ->form([EquipmentReviewResource::invoiceField($this->record->customer_id)->required()])
                ->action(function (array $data, Action $action) {
                    try {
                        app(EquipmentReviewService::class)->linkInvoice(auth()->user(), $this->record, (int) $data['invoice_id']);
                    } catch (ValidationException $exception) {
                        \Filament\Notifications\Notification::make()->title($exception->getMessage())->danger()->send();
                        $action->halt();
                    }
                    $this->record->refresh();
                }),
        ];
    }
}
