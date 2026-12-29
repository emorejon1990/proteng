<?php

use App\Filament\Shared\Resources\HistoryResource;
use App\Filament\Shared\Resources\HistoryResource\Pages\CreateHistory;
use App\Filament\Shared\Resources\HistoryResource\Pages\ListHistories;
use App\Models\History;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

require_once __DIR__.'/../Support/ProductionDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    setupTraceabilityDatabase();
    phaseOneUp();
    (require database_path('migrations/2025_10_02_192820_create_permission_tables.php'))->up();
    config(['permission.cache.store' => 'array']);
    app(PermissionRegistrar::class)->initializeCache();
    foreach (['Admin', 'Manager', 'Worker', 'Customer', 'Inst_Manager'] as $name) {
        Role::create(['name' => $name, 'guard_name' => 'web']);
    }
    $this->actor = User::findOrFail(1);
    $this->actingAs($this->actor);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->product = traceProduct();
    $this->event = $this->product->logHistory('Assembly', 'Original description', 'Stock');
});

afterEach(fn () => DB::disconnect('sqlite'));

it('rejects manual creation while allowing internal events', function ($role) {
    $this->actor->assignRole($role);
    Filament::setCurrentPanel(Filament::getPanel(strtolower($role)));
    expect(Gate::denies('create', History::class))->toBeTrue()
        ->and(HistoryResource::canCreate())->toBeFalse()
        ->and(HistoryResource::getPages())->not->toHaveKey('create')
        ->and(app('router')->has(HistoryResource::getRouteBaseName().'.create'))->toBeFalse();

    $before = History::count();
    Livewire::test(CreateHistory::class)->assertForbidden();
    Livewire::test(ListHistories::class)
        ->assertActionDoesNotExist('create')
        ->assertTableActionDoesNotExist('create')
        ->call('mountAction', 'create')
        ->call('callMountedAction');
    expect(History::count())->toBe($before);
    $this->product->logHistory('Filling', 'Automatic event', 'Production');
    expect(History::count())->toBe($before + 1);
})->with(['Admin', 'Manager']);

it('shows the full read-only timeline in date and ID order for one product', function ($role) {
    $this->actor->assignRole($role);
    Filament::setCurrentPanel(Filament::getPanel(strtolower($role)));
    $long = str_repeat('Detailed note ', 9)."\nEnd <example>";
    $this->event->update(['date' => '2026-10-10 12:00:00', 'description' => $long]);
    foreach (['First event', 'Second event', ''] as $description) {
        $this->product->history()->create(['date' => '2026-10-03 07:00:00', 'process' => 'Inspection', 'description' => $description, 'location' => 'Stock', 'user_id' => 1]);
    }
    traceProduct()->logHistory('Other', 'Another product only', 'Stock');
    $before = History::orderBy('id')->get()->toJson();
    $page = Livewire::test(ListHistories::class)->assertCanSeeTableRecords([$this->event])
        ->mountTableAction('view', $this->event)
        ->assertSee('Product History — Serial: '.$this->product->serial)
        ->assertSee('End <example>');
    $html = $page->instance()->getMountedTableAction()->getModalContent()->render();
    expect($html)->toContain('03/10/2026 — Inspection:', '10/10/2026 — Assembly:', e($long), 'No description provided.')
        ->not->toContain('Another product only', '<textarea', '<input', '<example>');
    expect(substr_count($html, '<li>'))->toBe(4)
        ->and(strpos($html, 'First event'))->toBeLessThan(strpos($html, 'Second event'))
        ->and(strpos($html, 'Second event'))->toBeLessThan(strpos($html, 'End &lt;example&gt;'))
        ->and(History::orderBy('id')->get()->toJson())->toBe($before);
})->with(['Admin', 'Manager']);

it('explains when all descriptions are blank', function () {
    $this->actor->assignRole('Admin');
    $this->event->update(['description' => '  ']);
    Livewire::test(ListHistories::class)->mountTableAction('view', $this->event)
        ->assertSee('No descriptions are available for this product.');
});

it('lets admins correct a description and delete one or several selected entries', function () {
    $this->actor->assignRole('Admin');
    $other = traceProduct()->logHistory('Other', 'Kept', 'Stock');
    $second = $this->product->logHistory('Filling', 'Second', 'Stock');
    $third = $this->product->logHistory('Test', 'Third', 'Stock');
    Livewire::test(ListHistories::class)
        ->assertTableActionVisible('edit', $this->event)->assertTableActionVisible('delete', $this->event)
        ->assertTableBulkActionVisible('delete')
        ->callTableAction('edit', $this->event, ['description' => 'Corrected', 'products_id' => $other->products_id])
        ->assertHasNoTableActionErrors();
    expect($this->event->fresh()->description)->toBe('Corrected')
        ->and($this->event->fresh()->products_id)->toBe($this->product->id);
    Livewire::test(ListHistories::class)->callTableAction('delete', $this->event);
    expect($this->event->fresh())->toBeNull();
    Livewire::test(ListHistories::class)->callTableBulkAction('delete', [$second, $third]);
    expect(History::pluck('id')->all())->toBe([$other->id]);
});

it('rejects direct and forged manager writes, including bulk deletion', function () {
    $this->actor->assignRole('Manager');
    Filament::setCurrentPanel(Filament::getPanel('manager'));
    expect(Gate::allows('view', $this->event))->toBeTrue()
        ->and(Gate::allows('update', $this->event))->toBeFalse()
        ->and(Gate::allows('delete', $this->event))->toBeFalse()
        ->and(Gate::allows('deleteAny', History::class))->toBeFalse()
        ->and(HistoryResource::getPages())->not->toHaveKey('edit');
    Livewire::test(ListHistories::class)->assertTableActionHidden('edit', $this->event)
        ->assertTableActionHidden('delete', $this->event)->assertTableBulkActionHidden('delete');
    foreach (['edit', 'delete'] as $name) {
        $page = Livewire::test(ListHistories::class)->call('mountTableAction', $name, (string) $this->event->id);
        if ($name === 'edit') {
            $page->set('mountedTableActionsData.0.description', 'Unauthorized correction');
        }
        $page->call('callMountedTableAction');
    }
    Livewire::test(ListHistories::class)->call('mountTableBulkAction', 'delete', [$this->event->id])
        ->call('callMountedTableBulkAction');
    expect($this->event->fresh()->description)->toBe('Original description');
});

it('checks authorization again when admin access is lost before confirmation', function () {
    $this->actor->assignRole(['Manager', 'Admin']);
    Filament::setCurrentPanel(Filament::getPanel('manager'));
    $page = Livewire::test(ListHistories::class)->mountTableBulkAction('delete', [$this->event]);
    $this->actor->removeRole('Admin');
    $page->call('callMountedTableBulkAction');
    expect($this->event->fresh()->description)->toBe('Original description');
});

it('does not grant other roles additional access or block automatic history', function ($role) {
    $this->actor->assignRole($role);
    expect(HistoryResource::canViewAny())->toBeFalse()
        ->and(Gate::denies('create', History::class))->toBeTrue()
        ->and(HistoryResource::canView($this->event))->toBeFalse()
        ->and(HistoryResource::canEdit($this->event))->toBeFalse()
        ->and(HistoryResource::canDelete($this->event))->toBeFalse()
        ->and(HistoryResource::canDeleteAny())->toBeFalse();
    $entry = $this->product->logHistory('Filling', 'Recorded automatically', 'Production');
    expect($entry->fresh()->products_id)->toBe($this->product->id);
})->with(['Worker', 'Customer', 'Inst_Manager']);
