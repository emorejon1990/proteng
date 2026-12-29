<?php

namespace App\Filament\Shared\Resources\InstallationResource\Pages;

use App\Filament\Shared\Resources\InstallationResource;
use App\Services\InstallationProgressService;
use App\Services\InstallationService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditInstallation extends EditRecord
{
    protected static string $resource = InstallationResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    #[\Livewire\Attributes\Locked]
    public array $originalWorkers = [];

    #[\Livewire\Attributes\Locked]
    public string $originalProgress;

    protected function afterFill(): void
    {
        $this->originalWorkers = $this->record->workers->modelKeys();
        $this->originalProgress = $this->progressVersion($this->record, $this->record->steps);
    }

    private function progressVersion(Model $record, $steps): string
    {
        return hash('sha256', serialize([$record->status, $record->getRawOriginal('performed_at'),
            $steps->sortBy('id')->map(fn ($step) => $step->getAttributes())->values()->all()]));
    }

    protected function beforeValidate(): void
    {
        [$locked] = app(InstallationProgressService::class)->lockRecords($this->record);
        if ($this->progressVersion($locked, $locked->steps()->lockForUpdate()->get()) !== $this->originalProgress) {
            throw ValidationException::withMessages(['data.status' => 'Installation progress changed. Reload before saving.']);
        }
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        [$installation] = app(InstallationProgressService::class)->lockRecords($record);
        $identityFields = [
            'equipment_id' => 'equipment_id',
            'customer_id' => 'customer_id',
            'customer_quickbooks_id' => 'customer_id',
        ];
        $errors = [];
        foreach ($identityFields as $attribute => $field) {
            if (array_key_exists($attribute, $data) && (string) $data[$attribute] !== (string) $installation->$attribute) {
                $errors['data.'.$field] = 'The customer and equipment are fixed once an installed product is recorded.';
            }
        }
        if ($errors && $installation->installedProducts()->lockForUpdate()->first()) {
            throw ValidationException::withMessages($errors);
        }

        $installation = app(InstallationService::class)->updateTeam($installation, $data['worker_ids'], $this->originalWorkers);
        unset($data['worker_ids'], $data['worker_user_id']);
        $this->record = $installation;

        if ($installation->performed_at && isset($data['performed_at'])
            && $installation->performed_at->format('Y-m-d H:i') === substr($data['performed_at'], 0, 16)) {
            unset($data['performed_at']);
        }

        return parent::handleRecordUpdate($installation, $data);
    }

    protected function afterSave(): void
    {
        app(InstallationService::class)->syncAssignment($this->record);
        if ($this->progressVersion($this->record, $this->record->steps()->lockForUpdate()->get()) === $this->originalProgress) {
            return;
        }
        if ($this->record->status === 'in_progress') {
            app(InstallationProgressService::class)->startIfNeeded($this->record);
        }
        if (in_array($this->record->status, ['in_progress', 'completed'], true)) {
            app(InstallationProgressService::class)->completeIfAllDone($this->record);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
