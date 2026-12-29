<?php

namespace App\Filament\Worker\Pages;

use App\Models\Installation;
use App\Models\InstallationStep;
use Filament\Pages\Page;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use App\Services\InstallationProgressService;
use App\Services\InstallationProductService;
use Livewire\Attributes\Locked;

class WorkerInstallationWizard extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static ?string $navigationLabel = 'My Installation';
    protected static ?string $navigationGroup = 'Installations';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'installations/current';
    protected static string $view = 'filament.worker.pages.worker-installation-wizard';

    #[Locked]
    public ?Installation $installation = null;
    public string $installationSerial = '';
    #[Locked]
    public array $steps = [];
    public int $currentStepIndex = 0;
    public bool $currentStepDone = false;
    public ?string $currentStepNotes = null;
    public bool $completed = false;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user && ($user->hasRole('Worker') || ($user->hasAnyRole(Installation::WORKER_ROLES)
            && $user->workerInstallations()->whereIn('status', ['draft', 'scheduled', 'in_progress'])->exists()));
    }

    public function hydrate(): void
    {
        if ($this->installation) {
            abort_unless($this->installation->hasWorker(Auth::user()), 403);
        }
    }

    public function assignedInstallations()
    {
        return Auth::user()->workerInstallations()->whereIn('status', ['draft', 'scheduled', 'in_progress'])
            ->latest('installations.id')->get();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->installation = Installation::query()
            ->with(['customer', 'equipment', 'steps'])
            ->whereHas('workers', fn ($query) => $query->whereKey(Auth::id()))
            ->when(request()->filled('installation'), fn ($query) => $query->whereKey(request()->integer('installation')))
            ->whereIn('status', ['draft', 'scheduled', 'in_progress'])
            ->latest('id')
            ->first();

        if (! $this->installation) {
            return;
        }

        app(InstallationProgressService::class)->startIfNeeded($this->installation, asWorker: true);
        $this->installation->refresh()->load(['customer', 'equipment', 'steps']);

        $this->steps = $this->installation->steps->sortBy('sort_order')->values()->toArray();
        $this->currentStepIndex = $this->firstPendingStepIndex();
        $this->hydrateCurrentStepState();
    }

    public function previousStep(): void
    {
        $this->saveCurrentStep();

        if ($this->currentStepIndex > 0) {
            $this->currentStepIndex--;
            $this->hydrateCurrentStepState();
        }
    }

    public function registerInstalledProduct(): void
    {
        abort_unless($this->installation, 404);
        $this->resetValidation('installationSerial');
        $record = app(InstallationProductService::class)->register($this->installation, $this->installationSerial, Auth::user(), asWorker: true);
        $this->installationSerial = '';
        $this->installation->refresh();

        Notification::make()->title('Installed serial recorded: '.$record->serial_number)->success()->send();
    }

    public function nextStep(): void
    {
        $this->saveCurrentStep();

        $step = $this->currentStep();
        if (! $step) {
            return;
        }

        if (($step['is_required'] ?? false) && ! $step['is_done']) {
            Notification::make()
                ->title('Debes marcar este paso como Done para continuar')
                ->warning()
                ->send();
            return;
        }

        if ($this->currentStepIndex >= (count($this->steps) - 1)) {
            $this->finishInstallation();
            return;
        }

        $this->currentStepIndex++;
        $this->hydrateCurrentStepState();
    }

    public function saveCurrentStep(): void
    {
        $step = $this->currentStep();
        if (! $step || ! $this->installation) {
            return;
        }

        $stepModel = InstallationStep::query()
            ->where('installation_id', $this->installation->id)
            ->find($step['id']);

        if (! $stepModel) {
            return;
        }

        app(InstallationProgressService::class)->markStep(
            $stepModel,
            $this->currentStepDone,
            $this->currentStepNotes,
            $step
        );

        $this->reloadStepsKeepingIndex();
    }

    public function finishInstallation(): void
    {
        if (! $this->installation) {
            return;
        }

        $this->saveCurrentStep();

        $completed = app(InstallationProgressService::class)->completeIfAllDone($this->installation->refresh(), asWorker: true);

        if (! $completed) {
            Notification::make()
                ->title('Aún faltan pasos por completar')
                ->danger()
                ->send();
            return;
        }

        $this->completed = true;
        $this->installation->refresh();

        Notification::make()
            ->title('Installation completed')
            ->success()
            ->send();
    }

    public function progressLabel(): string
    {
        $total = count($this->steps);
        $current = $total > 0 ? $this->currentStepIndex + 1 : 0;

        return "Step {$current} of {$total}";
    }

    public function currentStep(): ?array
    {
        return $this->steps[$this->currentStepIndex] ?? null;
    }

    protected function firstPendingStepIndex(): int
    {
        foreach ($this->steps as $index => $step) {
            if (! ($step['is_done'] ?? false)) {
                return $index;
            }
        }

        return 0;
    }

    protected function hydrateCurrentStepState(): void
    {
        $step = $this->currentStep();

        if (! $step) {
            $this->currentStepDone = false;
            $this->currentStepNotes = null;
            return;
        }

        $this->currentStepDone = (bool) ($step['is_done'] ?? false);
        $this->currentStepNotes = $step['notes'] ?? null;
    }

    protected function reloadStepsKeepingIndex(): void
    {
        if (! $this->installation) {
            return;
        }

        $this->installation->refresh()->load('steps');
        $this->steps = $this->installation->steps->sortBy('sort_order')->values()->toArray();

        if ($this->currentStepIndex > count($this->steps) - 1) {
            $this->currentStepIndex = max(count($this->steps) - 1, 0);
        }

        $this->hydrateCurrentStepState();
    }
}
