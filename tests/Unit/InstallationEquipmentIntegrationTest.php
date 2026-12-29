<?php

use App\Filament\Shared\Resources\EquipmentResource\Pages\CreateEquipment;
use App\Filament\Shared\Resources\EquipmentResource\Pages\EditEquipment;
use App\Filament\Shared\Resources\EquipmentResource\Pages\ListEquipment;
use App\Filament\Shared\Resources\EquipmentBrandResource\Pages\ManageEquipmentBrands;
use App\Filament\Shared\Resources\EquipmentModelResource\Pages\ManageEquipmentModels;
use App\Filament\Shared\Resources\InstallationResource\Pages\CreateInstallation;
use App\Filament\Shared\Resources\ManualResource\Pages\ListManuals;
use App\Filament\Shared\Resources\ManualResource\Pages\ViewManual;
use App\Filament\Shared\Resources\InstallationResource\Pages\EditInstallation;
use App\Filament\Shared\Resources\InstallationResource\Pages\ViewInstallation;
use App\Filament\Shared\Resources\ProductsResource\Pages\ListProducts;
use App\Filament\Worker\Pages\WorkerInstallationWizard;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\EquipmentBrand;
use App\Models\EquipmentModel;
use App\Models\Manual;
use App\Models\InstalledProduct;
use App\Models\User;
use App\Services\InstallationProductService;
use App\Services\InstallationProgressService;
use App\Services\InstallationService;
use App\Services\DistributionSelectionService;
use App\Services\EquipmentOwnershipService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);
require_once __DIR__.'/../Support/ProductionDatabase.php';
require_once __DIR__.'/../Support/InvoiceDatabase.php';

beforeEach(function () {
    setupTraceabilityDatabase();
    invoiceIntegrationUp();
    phaseOneUp();
    config(['permission.cache.store' => 'array', 'production.catalog_ids' => []]);
    app(PermissionRegistrar::class)->initializeCache();
    foreach (['Admin', 'Worker', 'Inst_Manager', 'Manager'] as $role) {
        Role::create(['name' => $role, 'guard_name' => 'web']);
    }
    $this->actor = User::findOrFail(1)->assignRole('Admin');
    $this->actingAs($this->actor);
    $this->worker = User::create(['name' => 'Worker', 'email' => 'installation-worker@example.test', 'password' => 'test'])->assignRole('Worker');
    $this->manager = User::create(['name' => 'Installer', 'email' => 'installation-manager@example.test', 'password' => 'test'])->assignRole('Inst_Manager');
    $this->equipment = Equipment::create(['brand' => 'Historical', 'model' => 'Fleet', 'company' => 'Buyer']);
    $this->customer = Customer::create(['display_name' => 'Buyer', 'quickbooks_id' => '200']);
    DB::table('locations')->insert(['id' => 44, 'name' => 'Stock']);
    DB::table('status')->insert(['id' => 56, 'name' => 'Ready']);
    DB::table('wo_status')->insert([['id' => 13, 'name' => 'inProcess'], ['id' => 16, 'name' => 'Ready']]);

    foreach (['2025_10_20_141101_create_goods_table.php', '2025_10_20_141305_create_equi_goods_table.php',
        '2025_11_03_161746_create_equi_asset_table.php', '2026_01_08_142455_create_installed_products_table.php',
        '2026_10_13_130000_add_distribution_location.php', '2026_10_13_130100_add_distribution_selection_snapshot.php',
        '2026_11_27_100000_add_identifier_to_equipment_table.php',
        '2026_11_27_110000_add_traceability_to_installed_products_table.php',
        '2026_11_27_111000_add_installed_location.php'] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    $this->installationData = ['customer_id' => $this->customer->id, 'equipment_id' => $this->equipment->id,
        'status' => 'draft', 'worker_user_id' => $this->worker->id, 'inst_manager_user_id' => $this->manager->id];
});

it('installs a dispatched serial only for the matching customer and shows its history in all three resources', function () {
    $installation = app(InstallationService::class)->create($this->installationData);
    Customer::create(['display_name' => 'Other buyer', 'quickbooks_id' => 'different-customer']);
    $order = traceOrder(23);
    $order->update(['status_id' => 13, 'customer_quickbooks_id' => 'different-customer']);
    DB::table('wo_ass')->insert(['work_order_id' => $order->id, 'asset_id' => 31, 'quantity' => 1]);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $distribution = app(DistributionSelectionService::class);
    $distribution->reserve($order->id, 31, $product->serial, $this->actor);
    $distribution->confirm($order->id, $this->actor);
    app(InstallationProgressService::class)->startIfNeeded($installation);
    expect(fn () => app(InstallationProductService::class)->register($installation, $product->serial, $this->worker))
        ->toThrow(ValidationException::class);

    $order->update(['customer_quickbooks_id' => $this->customer->quickbooks_id]);
    $this->actingAs($this->worker);
    Filament::setCurrentPanel(Filament::getPanel('worker'));
    Livewire::test(WorkerInstallationWizard::class)
        ->set('installationSerial', $product->serial)->call('registerInstalledProduct')
        ->assertHasNoErrors()->assertSee($product->serial);

    $this->actingAs($this->actor);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ViewInstallation::class, ['record' => $installation->getRouteKey()])->assertSee($product->serial);
    Livewire::test(ListEquipment::class)->mountTableAction('installedProducts', $this->equipment)->assertSee($product->serial);
    Livewire::test(ListProducts::class)->mountTableAction('traceability', $product->fresh())
        ->assertSee('Installation registered')->assertSee('Distribution confirmed');
});

afterEach(fn () => DB::disconnect('sqlite'));

function equipmentCatalogUp(): void
{
    if (! \Illuminate\Support\Facades\Schema::hasTable('manuals')) {
        (require database_path('migrations/2025_10_20_140936_create_manuals_table.php'))->up();
    }
    foreach (['2026_11_27_120000_create_equipment_catalog_and_ownership.php',
        '2026_11_27_121000_backfill_equipment_catalog.php'] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
}

it('protects the recorded customer and equipment while allowing other installation edits', function () {
    $installation = app(InstallationService::class)->create($this->installationData);
    app(InstallationProgressService::class)->startIfNeeded($installation);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $link = app(InstallationProductService::class)->register($installation, $product->serial, $this->worker);
    $otherEquipment = Equipment::create(['brand' => 'Other', 'model' => 'Fleet', 'company' => 'Buyer']);
    $otherCustomer = Customer::create(['display_name' => 'Other buyer', 'quickbooks_id' => '201']);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(EditInstallation::class, ['record' => $installation->getRouteKey()])
        ->fillForm(['equipment_id' => $otherEquipment->id, 'customer_id' => $otherCustomer->id])
        ->call('save')->assertHasFormErrors(['equipment_id', 'customer_id']);

    $installation->refresh();
    expect($installation->equipment_id)->toBe($link->equipment_id)
        ->and($installation->customer_id)->toBe($link->customer_id)
        ->and($installation->assignment->equipment_id)->toBe($link->equipment_id)
        ->and($installation->assignment->customer_id)->toBe($link->customer_id);

    Livewire::test(EditInstallation::class, ['record' => $installation->getRouteKey()])
        ->fillForm(['performed_at' => '2026-11-27 10:00:00'])->call('save')->assertHasNoFormErrors();
    expect($installation->fresh()->performed_at->format('Y-m-d H:i'))->toBe('2026-11-27 10:00');
});

it('creates edits searches and displays optional free form equipment identifiers', function () {
    equipmentCatalogUp();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $model = $this->equipment->fresh()->catalogModel;
    $data = ['equipment_brand_id' => $model->equipment_brand_id, 'equipment_model_id' => $model->id,
        'customer_id' => $this->customer->id, 'equi_goods' => [], 'equi_asset' => []];
    foreach (['FLEET / 12-Z', 'FLEET / 12-Z', null] as $identifier) {
        Livewire::test(CreateEquipment::class)->fillForm($data + ['identifier' => $identifier])->call('create')->assertHasNoFormErrors();
    }
    expect($this->equipment->fresh()->identifier)->toBeNull();
    expect(Equipment::where('identifier', 'FLEET / 12-Z')->count())->toBe(2)
        ->and(Equipment::where('identifier', 'FLEET / 12-Z')->firstOrFail()->company)->toBe('')
        ->and($this->equipment->fresh()->company)->toBe('Buyer');
    $record = Equipment::whereNotNull('identifier')->firstOrFail();
    $vin = '1HGCM82633A004352';
    Livewire::test(EditEquipment::class, ['record' => $record->getRouteKey()])
        ->fillForm(['identifier' => $vin])->call('save')->assertHasNoFormErrors();
    Livewire::test(ListEquipment::class)->searchTable($vin)->assertCanSeeTableRecords([$record->fresh()])
        ->assertCanNotSeeTableRecords([$this->equipment])
        ->mountTableAction('view', $record->fresh())->assertSee($vin);
});

it('records stock once and keeps equipment customer order inventory and audit consistent', function () {
    $installation = app(InstallationService::class)->create($this->installationData);
    app(InstallationProgressService::class)->startIfNeeded($installation);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $service = app(InstallationProductService::class);
    $record = $service->register($installation, strtolower($product->serial), $this->worker);
    expect($service->register($installation, $product->serial, $this->worker)->id)->toBe($record->id)
        ->and($record->product_id)->toBe($product->id)
        ->and($record->serial_number)->toBe($product->serial)
        ->and($record->customer_id)->toBe($this->customer->id)
        ->and($record->equipment_id)->toBe($this->equipment->id)
        ->and($record->registered_by)->toBe($this->worker->id)
        ->and($record->work_order_id)->toBe($installation->work_order_id)
        ->and($installation->installedProducts()->count())->toBe(1)
        ->and($this->equipment->installedProducts()->count())->toBe(1)
        ->and($product->installedProducts()->count())->toBe(1)
        ->and($product->fresh()->status->name)->toBe('Installed')
        ->and($product->fresh()->location->name)->toBe('Installed')
        ->and($product->history()->where('process', 'Installation registered')->count())->toBe(1);
    $otherEquipment = Equipment::create(['brand' => 'Another', 'model' => 'Y', 'company' => 'Buyer']);
    $other = app(InstallationService::class)->create(array_replace($this->installationData, ['equipment_id' => $otherEquipment->id]));
    app(InstallationProgressService::class)->startIfNeeded($other);
    expect(fn () => $service->register($other, $product->serial, $this->actor))->toThrow(ValidationException::class);
});

it('rejects unauthorized operators and rolls inventory and the installed row back when audit fails', function () {
    $installation = app(InstallationService::class)->create($this->installationData);
    app(InstallationProgressService::class)->startIfNeeded($installation);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $unassigned = User::create(['name' => 'Other', 'email' => 'other-installer@example.test', 'password' => 'test'])->assignRole('Worker');
    $service = app(InstallationProductService::class);
    expect(fn () => $service->register($installation, $product->serial, $unassigned))->toThrow(HttpException::class);
    DB::statement('CREATE TRIGGER fail_installation_audit BEFORE INSERT ON history BEGIN SELECT RAISE(ABORT, "audit failed"); END');
    expect(fn () => $service->register($installation, $product->serial, $this->actor))->toThrow(QueryException::class);
    expect(InstalledProduct::count())->toBe(0)->and($product->fresh()->location_id)->toBe(44)
        ->and($product->fresh()->status_id)->toBe(56)->and($product->fresh()->work_order_id)->toBeNull();
});

it('allows at most one installation to commit when two operators scan the same serial concurrently', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('Requires independent test processes.');
    }

    $first = app(InstallationService::class)->create($this->installationData);
    $equipment = Equipment::create(['brand' => 'Other', 'model' => 'Fleet', 'company' => 'Buyer']);
    $second = app(InstallationService::class)->create(array_replace($this->installationData, ['equipment_id' => $equipment->id]));
    foreach ([$first, $second] as $installation) {
        app(InstallationProgressService::class)->startIfNeeded($installation);
    }
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    runInstallationInventoryRace([
        ['installation' => $first->id, 'serial' => $product->serial],
        ['installation' => $second->id, 'serial' => $product->serial],
    ], function (PDO $database) {
        expect((int) $database->query('select count(*) from installed_products')->fetchColumn())->toBe(1);
        expect((int) $database->query("select count(*) from history where process = 'Installation registered'")->fetchColumn())->toBe(1);
    });
});

function runInstallationInventoryRace(array $requests, Closure $assertDatabase): void
{
    $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'proteng-installation-test-'.bin2hex(random_bytes(12)).'.sqlite';
    $workers = [];

    try {
        DB::statement('VACUUM INTO ?', [$file]);
        foreach ($requests as $request) {
            $process = proc_open([PHP_BINARY, base_path('tests/Support/installation-concurrency-worker.php')],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start an isolated installation worker.');
            }
            $workers[] = [$process, $pipes];
            fwrite($pipes[0], json_encode(['file' => $file] + $request, JSON_THROW_ON_ERROR)."\n");
            fflush($pipes[0]);
            stream_set_timeout($pipes[1], 30);
            expect(trim(fgets($pipes[1]) ?: ''))->toBe('READY');
        }
        foreach ($workers as [$process, $pipes]) {
            fwrite($pipes[0], "GO\n");
            fclose($pipes[0]);
        }
        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $outcomes[] = trim(fgets($pipes[1]) ?: '');
            expect(stream_get_contents($pipes[2]))->toBe('');
            fclose($pipes[1]);
            fclose($pipes[2]);
            expect(proc_close($process))->toBe(0);
        }
        expect(array_count_values($outcomes)['DONE'] ?? 0)->toBe(1);
        foreach ($outcomes as $outcome) {
            expect($outcome)->toBeIn(['DONE', 'REJECTED', 'BLOCKED']);
        }
        $database = new PDO('sqlite:'.$file);
        $assertDatabase($database);
        $database = null;
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        if (is_file($file)) {
            unlink($file);
        }
    }
}

it('normalizes legacy catalogs and copies one shared guide without touching previous installations', function () {
    $legacy = $this->equipment;
    $same = Equipment::create(['brand' => ' historical ', 'model' => ' FLEET ', 'company' => 'Other', 'identifier' => 'B-2']);
    $empty = Equipment::create(['brand' => ' ', 'model' => 'Fleet', 'company' => 'Other']);
    $step = ['title' => 'Check', 'description' => 'Shared note', 'sort_order' => 2, 'is_required' => true, 'img' => 'equipment-steps/example.png'];
    $legacy->installationTemplateSteps()->create($step);
    $same->installationTemplateSteps()->create($step);
    $prior = app(InstallationService::class)->create($this->installationData);
    $before = $prior->steps()->firstOrFail()->getRawOriginal();
    (require database_path('migrations/2025_10_20_140936_create_manuals_table.php'))->up();
    $originalManualId = DB::table('manuals')->insertGetId(['equipment_id' => $legacy->id, 'descript' => '<p>Before migration</p>']);

    equipmentCatalogUp();
    $legacy->refresh();
    $same->refresh();
    expect(EquipmentBrand::count())->toBe(1)->and(EquipmentModel::count())->toBe(1)
        ->and($legacy->equipment_model_id)->toBe($same->equipment_model_id)
        ->and($legacy->customer_id)->toBeNull()->and($same->identifier)->toBe('B-2')
        ->and($empty->fresh()->equipment_model_id)->toBeNull()
        ->and($legacy->installationTemplateSteps()->count())->toBe(1)
        ->and($legacy->catalogModel->templateSteps()->sole()->img)->toBe($step['img'])
        ->and($legacy->manual()->findOrFail($originalManualId)->descript)->toBe('<p>Before migration</p>');
    expect(fn () => $legacy->catalogModel()->delete())->toThrow(QueryException::class);

    expect(fn () => app(InstallationService::class)->create($this->installationData))->toThrow(ValidationException::class);
    app(EquipmentOwnershipService::class)->transfer($same, $this->customer->id, $this->actor, 'Initial ownership');
    $legacy->catalogModel->templateSteps()->update(['title' => 'Updated check']);
    (require database_path('migrations/2026_11_27_121000_backfill_equipment_catalog.php'))->up();
    expect(EquipmentBrand::count())->toBe(1)->and(EquipmentModel::count())->toBe(1)
        ->and($legacy->catalogModel->templateSteps()->sole()->title)->toBe('Updated check');
    $new = app(InstallationService::class)->create(array_replace($this->installationData, ['equipment_id' => $same->id]));
    expect($new->steps()->sole()->title)->toBe('Updated check')
        ->and($prior->steps()->sole()->getRawOriginal())->toBe($before);

    $manual = Manual::create(['equipment_id' => $legacy->id, 'equipment_model_id' => $legacy->equipment_model_id, 'descript' => '<p>Original</p>']);
    $machineOnly = Manual::create(['equipment_id' => $legacy->id, 'descript' => '<p>Machine only</p>']);
    expect($same->catalogModel->manuals()->sole()->id)->toBe($manual->id)
        ->and($legacy->manual()->findOrFail($manual->id)->descript)->toBe('<p>Original</p>');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ListManuals::class)->filterTable('equipment', $same->id)
        ->assertCanSeeTableRecords([$manual])->assertCanNotSeeTableRecords([$machineOnly]);
    $modelOnly = Manual::create(['equipment_model_id' => $same->equipment_model_id, 'descript' => '<p>Shared content</p>']);
    Livewire::test(ViewManual::class, ['record' => $modelOnly->id])->assertSee('Shared content');
});

it('preserves divergent guides and blocks a new installation pending explicit model review', function () {
    $other = Equipment::create(['brand' => 'historical', 'model' => 'FLEET', 'company' => 'Buyer']);
    $this->equipment->installationTemplateSteps()->create(['title' => 'Guide A']);
    $other->installationTemplateSteps()->create(['title' => 'Guide B']);
    equipmentCatalogUp();
    $machine = $other->fresh();
    $model = $machine->catalogModel;
    expect($model->guide_needs_review)->toBeTrue()
        ->and($model->templateSteps()->count())->toBe(0)
        ->and($other->installationTemplateSteps()->sole()->title)->toBe('Guide B')
        ->and($this->equipment->installationTemplateSteps()->sole()->title)->toBe('Guide A');
    app(EquipmentOwnershipService::class)->transfer($machine, $this->customer->id, $this->actor);
    expect(fn () => app(InstallationService::class)->create(array_replace($this->installationData, ['equipment_id' => $machine->id])))
        ->toThrow(ValidationException::class);
    $model->templateSteps()->create(['title' => 'Reviewed guide']);
    $model->update(['guide_needs_review' => false]);
    $installation = app(InstallationService::class)->create(array_replace($this->installationData, ['equipment_id' => $machine->id]));
    expect($installation->steps()->sole()->title)->toBe('Reviewed guide');
});

it('enforces ownership transfer rules while preserving completed installations and installed products', function () {
    equipmentCatalogUp();
    $service = app(EquipmentOwnershipService::class);
    $machine = $this->equipment->fresh();
    $machine->catalogModel->templateSteps()->create(['title' => 'Check equipment']);
    $service->transfer($machine, $this->customer->id, $this->actor);
    $machine->refresh();
    $newOwner = Customer::create(['display_name' => 'New owner', 'quickbooks_id' => '201']);
    $installed = app(InstallationService::class)->create($this->installationData);
    expect(fn () => $service->transfer($machine, $newOwner->id, $this->actor))->toThrow(ValidationException::class);
    expect(fn () => $service->transfer($machine, $newOwner->id, $this->worker))->toThrow(AuthorizationException::class);

    app(InstallationProgressService::class)->startIfNeeded($installed);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $link = app(InstallationProductService::class)->register($installed, $product->serial, $this->worker);
    $installed->steps()->update(['is_done' => true]);
    app(InstallationProgressService::class)->completeIfAllDone($installed);
    $prior = $installed->fresh()->getRawOriginal();
    $previousOrder = $installed->workOrder()->firstOrFail()->getRawOriginal();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(EditEquipment::class, ['record' => $machine->id])
        ->callAction('transferOwnership', ['customer_id' => $newOwner->id, 'reason' => 'Fleet sale'])
        ->assertHasNoActionErrors()->mountAction('ownershipHistory')->assertSee('Fleet sale');
    $transfer = $machine->ownershipTransfers()->firstOrFail();
    expect($machine->fresh()->customer_id)->toBe($newOwner->id)
        ->and($transfer->previous_customer_id)->toBe($this->customer->id)
        ->and($transfer->new_customer_id)->toBe($newOwner->id)
        ->and($transfer->user_id)->toBe($this->actor->id)
        ->and($transfer->reason)->toBe('Fleet sale')
        ->and($installed->fresh()->getRawOriginal())->toBe($prior)
        ->and($installed->workOrder()->firstOrFail()->getRawOriginal())->toBe($previousOrder)
        ->and($link->fresh()->customer_id)->toBe($this->customer->id)
        ->and($link->fresh()->serial_number)->toBe($product->serial);
    expect(fn () => $service->transfer($machine, $newOwner->id, $this->actor))->toThrow(ValidationException::class);
    expect(fn () => app(InstallationService::class)->create($this->installationData))->toThrow(ValidationException::class);
    $next = app(InstallationService::class)->create(array_replace($this->installationData, ['customer_id' => $newOwner->id]));
    expect($next->customer_id)->toBe($newOwner->id)->and($next->workOrder->customer_quickbooks_id)->toBe('201');
    expect(fn () => $service->update($machine, ['equipment_brand_id' => $machine->catalogModel->equipment_brand_id,
        'equipment_model_id' => $machine->equipment_model_id, 'identifier' => 'REPLACED'], $this->actor))->toThrow(ValidationException::class);
    expect(Gate::forUser($this->worker)->allows('create', Equipment::class))->toBeFalse()
        ->and(Gate::forUser($this->worker)->allows('update', $machine))->toBeFalse()
        ->and(Gate::forUser($this->actor)->allows('delete', $machine))->toBeFalse();
});

it('filters model choices by brand and prevents normalized duplicates and forged pairs', function () {
    equipmentCatalogUp();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ManageEquipmentBrands::class)->callAction('create', ['name' => '  Heavy   Duty '])->assertHasNoActionErrors();
    $brand = EquipmentBrand::where('name', 'Heavy Duty')->sole();
    Livewire::test(ManageEquipmentModels::class)->callAction('create', [
        'name' => '  Lift A  ', 'equipment_brand_id' => $brand->id,
    ])->assertHasNoActionErrors();
    $first = $brand->models()->sole();
    $other = EquipmentBrand::create(['name' => 'Other']);
    $second = $other->models()->create(['name' => 'Lift A']);
    expect($brand->fresh()->name)->toBe('Heavy Duty')
        ->and($first->fresh()->name)->toBe('Lift A');
    expect(fn () => EquipmentBrand::create(['name' => 'heavy duty']))->toThrow(QueryException::class);
    expect(fn () => $brand->models()->create(['name' => 'LIFT   A']))->toThrow(QueryException::class);
    $page = Livewire::test(CreateEquipment::class)->fillForm(['equipment_brand_id' => $brand->id]);
    $options = $page->instance()->getFormSelectOptions('data.equipment_model_id');
    expect(array_map('intval', array_column($options, 'value')))->toBe([$first->id]);
    expect(fn () => app(EquipmentOwnershipService::class)->create(['equipment_brand_id' => $brand->id,
        'equipment_model_id' => $second->id, 'company' => 'Buyer', 'customer_id' => $this->customer->id], $this->actor))
        ->toThrow(ValidationException::class);

    $this->actor->syncRoles(['Manager']);
    expect(Gate::forUser($this->actor)->allows('create', Equipment::class))->toBeTrue()
        ->and(Gate::forUser($this->actor)->allows('transfer', $this->equipment))->toBeTrue();
    Filament::setCurrentPanel(Filament::getPanel('manager'));
    Livewire::test(ManageEquipmentBrands::class)->callTableAction('edit', $brand, ['name' => 'Heavy Equipment'])
        ->assertHasNoTableActionErrors();
    Livewire::test(ManageEquipmentModels::class)->callTableAction('edit', $first, ['name' => 'Forklift A'])
        ->assertHasNoTableActionErrors();
    expect($brand->fresh()->name)->toBe('Heavy Equipment')
        ->and($first->fresh()->name)->toBe('Forklift A')
        ->and($first->fresh()->equipment_brand_id)->toBe($brand->id);
});

it('copies the published model guide from the new Installation form', function () {
    $this->equipment->installationTemplateSteps()->create(['title' => 'Model checklist', 'sort_order' => 1]);
    equipmentCatalogUp();
    $machine = $this->equipment->fresh();
    app(EquipmentOwnershipService::class)->transfer($machine, $this->customer->id, $this->actor);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(CreateInstallation::class)
        ->fillForm(['worker_ids' => [$this->worker->id, $this->manager->id]] + $this->installationData)
        ->set('data.equipment_id', (string) $machine->id)
        ->call('create')->assertHasNoFormErrors();
    expect($machine->installations()->sole()->workers)->toHaveCount(2);
    expect($machine->installations()->sole()->steps()->sole()->title)->toBe('Model checklist');
});

function equipmentReviewFixture($test): array
{
    equipmentCatalogUp();
    (require database_path('migrations/2026_12_03_100000_create_equipment_reviews.php'))->up();
    (require database_path('migrations/2026_12_03_110000_add_equipment_review_return_tracking.php'))->up();
    DB::table('locations')->insert(['name' => 'Review']);
    DB::table('status')->insert(['name' => 'InProcess']);
    $equipment = $test->equipment->fresh();
    $equipment->catalogModel->templateSteps()->create(['title' => 'Install']);
    app(EquipmentOwnershipService::class)->transfer($equipment, $test->customer->id, $test->actor);
    $installation = app(InstallationService::class)->create($test->installationData);
    app(InstallationProgressService::class)->startIfNeeded($installation);
    $source = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $old = app(InstallationProductService::class)->register($installation, $source->serial, $test->worker);

    return [$equipment->fresh(), $installation, $old, [
        'equipment_id' => $equipment->id, 'customer_id' => $test->customer->id, 'visited_on' => '2026-12-03',
    ]];
}

it('saves draft findings and completes only after all THIA and applicable electrical checks', function () {
    [$equipment, $installation, $old, $data] = equipmentReviewFixture($this);
    $second = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    app(InstallationProductService::class)->register($installation, $second->serial, $this->worker);
    $service = app(App\Services\EquipmentReviewService::class);
    $review = $service->start($this->worker, $data);
    expect($review->items()->count())->toBe(2)->and($review->invoice_id)->toBeNull();
    $later = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    app(InstallationProductService::class)->register($installation, $later->serial, $this->worker);
    expect($review->items()->count())->toBe(2);
    expect(fn () => $service->start($this->actor, $data))->toThrow(ValidationException::class);
    expect(fn () => $service->save($this->worker, $review, [], true))->toThrow(ValidationException::class);
    $checks = array_fill_keys(array_keys($service::PRODUCT), ['found' => 'pass', 'final' => 'pass']);
    $checks['zip_ties'] = ['found' => 'defect', 'action' => 'Replaced', 'final' => 'pass', 'notes' => 'Cracked'];
    $id = $review->items()->first()->id;
    \Illuminate\Support\Facades\Storage::fake('local');
    $photo = 'equipment-reviews/'.$review->id.'/evidence.jpg';
    \Illuminate\Support\Facades\Storage::disk('local')->put($photo, 'review photo fixture');
    $checks['zip_ties']['photos'] = [$photo];
    $service->save($this->worker, $review, ['items' => [$id => $checks]]);
    expect($review->items()->findOrFail($id)->findings['zip_ties']['action'])->toBe('Replaced')
        ->and($review->items()->findOrFail($id)->findings['zip_ties']['photos'])->toBe([$photo]);
    $electrical = array_fill_keys(array_keys($service::ELECTRICAL), ['found' => 'pass', 'final' => 'pass']);
    $items = $review->items()->pluck('id')->mapWithKeys(fn ($item) => [$item => $checks])->all();
    $request = ['items' => $items, 'electrical_present' => true, 'sound_present' => true, 'electrical_findings' => $electrical];
    $missingSound = $request;
    unset($missingSound['electrical_findings']['sound']);
    expect(fn () => $service->save($this->worker, $review, $missingSound, true))->toThrow(ValidationException::class);
    $review = $service->save($this->worker, $review, $request, true);
    expect($review->closed_by)->toBe($this->worker->id)->and($review->electrical_findings['button']['final'])->toBe('pass')
        ->and($review->electrical_findings['light']['final'])->toBe('pass')->and($review->electrical_findings['sound']['final'])->toBe('pass');
    expect(fn () => $service->save($this->worker, $review, ['notes' => 'Changed']))->toThrow(AuthorizationException::class);
});

it('uses local customer invoices and preserves review history after an ownership transfer', function () {
    [$equipment, $installation, $old, $data] = equipmentReviewFixture($this);
    $invoice = App\Models\Invoice::create(['customer_id' => $this->customer->id, 'invoice_number' => 'RV-101',
        'quickbooks_id' => '1001', 'realm_id' => 'fixture', 'total' => 100, 'balance' => 100, 'status' => 'open']);
    $other = Customer::create(['display_name' => 'Next owner', 'quickbooks_id' => '201']);
    $otherInvoice = App\Models\Invoice::create(['customer_id' => $other->id, 'quickbooks_id' => '1002',
        'realm_id' => 'fixture', 'total' => 100, 'balance' => 100, 'status' => 'open']);
    $service = app(App\Services\EquipmentReviewService::class);
    expect(fn () => $service->start($this->actor, array_replace($data, ['customer_id' => $other->id])))->toThrow(ValidationException::class);
    expect(fn () => $service->start($this->actor, $data + ['invoice_id' => $otherInvoice->id]))->toThrow(ValidationException::class);
    $review = $service->start($this->actor, $data + ['invoice_id' => $invoice->id]);
    $checks = array_fill_keys(array_keys($service::PRODUCT), ['found' => 'pass', 'final' => 'pass']);
    $service->save($this->actor, $review, ['items' => [$review->items()->sole()->id => $checks], 'electrical_present' => false], true);
    $second = $service->start($this->worker, $data);
    expect(fn () => $service->linkInvoice($this->worker, $second, $invoice->id))->toThrow(ValidationException::class);
    $service->save($this->worker, $second, ['items' => [$second->items()->sole()->id => $checks], 'electrical_present' => false], true);
    $installation->steps()->update(['is_done' => true]);
    app(InstallationProgressService::class)->completeIfAllDone($installation);
    app(EquipmentOwnershipService::class)->transfer($equipment, $other->id, $this->actor);
    $service->linkInvoice($this->actor, $second, $invoice->id);
    expect($review->fresh()->invoice_id)->toBe($invoice->id)->and($second->fresh()->invoice_id)->toBe($invoice->id)
        ->and($second->fresh()->customer_id)->toBe($this->customer->id)->and($second->items()->sole()->serial)->toBe($old->serial_number);
});

it('replaces a damaged serial once and keeps the old installation record', function () {
    [$equipment, $installation, $old, $data] = equipmentReviewFixture($this);
    $replacement = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $service = app(App\Services\EquipmentReviewService::class);
    $review = $service->start($this->worker, $data);
    $item = $review->items()->sole();
    expect(fn () => $service->replace($this->worker, $review, $item->id, $replacement->serial, 'Damage'))->toThrow(ValidationException::class);
    $service->save($this->worker, $review, ['items' => [$item->id => [
        'zip_ties' => ['found' => 'defect', 'final' => 'pass', 'action' => 'Replaced', 'notes' => 'Damaged tie'],
        'p_clamps' => ['found' => 'defect', 'final' => 'pass', 'action' => 'Tightened', 'notes' => 'Loose'],
    ]]]);
    expect(fn () => $service->replace($this->worker, $review, $item->id, $replacement->serial, 'Fasteners', true))->toThrow(ValidationException::class);
    expect($old->fresh()->removed_at)->toBeNull();
    $service->save($this->worker, $review, ['items' => [$item->id => ['physical' => ['found' => 'defect', 'notes' => 'Damage']]]]);
    expect(fn () => $service->replace($this->worker, $review, $item->id, $replacement->serial, '', true))->toThrow(ValidationException::class);
    $service->replace($this->worker, $review, $item->id, $replacement->serial, 'Damage', true);
    $different = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    expect(fn () => $service->replace($this->worker, $review, $item->id, $different->serial, 'Damage', true))
        ->toThrow(ValidationException::class);
    expect($different->fresh()->location_id)->toBe(44);
    expect(fn () => $service->replace($this->worker, $review, $item->id, $replacement->serial, '', true))->toThrow(ValidationException::class);
    $service->replace($this->worker, $review, $item->id, $replacement->serial, 'Damage', true);
    expect($old->fresh()->removed_at)->not->toBeNull()
        ->and($old->fresh()->installation_id)->toBe($installation->id)
        ->and($old->product->fresh()->location->name)->toBe('Field Return')
        ->and($item->fresh()->received_at)->toBeNull()
        ->and($item->fresh()->removal_confirmed_at)->not->toBeNull()
        ->and($item->fresh()->replacement_serial)->toBe($replacement->serial)
        ->and($replacement->fresh()->location->name)->toBe('Installed')
        ->and($equipment->installedProducts()->whereNull('removed_at')->sole()->product_id)->toBe($replacement->id)
        ->and($replacement->history()->count())->toBe(1);
    $checks = array_fill_keys(array_keys($service::PRODUCT), ['found' => 'pass', 'final' => 'pass']);
    $checks['physical'] = ['found' => 'defect', 'final' => 'pass', 'action' => 'Replaced', 'notes' => 'Damage'];
    $service->save($this->worker, $review, ['items' => [$item->id => $checks], 'electrical_present' => false], true);
    expect($service->start($this->worker, $data)->items()->sole()->serial)->toBe($replacement->serial);
    expect($installation->installedProductHistory()->orderBy('id')->pluck('serial_number')->all())
        ->toBe([$old->serial_number, $replacement->serial]);
    expect(fn () => $service->receive($this->worker, $review, $item->id))->toThrow(AuthorizationException::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ViewInstallation::class, ['record' => $installation->id])
        ->assertSee($old->serial_number)->assertSee($replacement->serial)->assertSee('Removed');
    Livewire::test(ListEquipment::class)->mountTableAction('installedProducts', $equipment)
        ->assertSee($old->serial_number)->assertSee($replacement->serial);
    Livewire::test(ListProducts::class)->mountTableAction('traceability', $replacement->fresh())
        ->assertSee($old->serial_number.' replaced by '.$replacement->serial);
    Livewire::test(App\Filament\Shared\Resources\EquipmentReviewResource\Pages\ViewEquipmentReview::class, ['record' => $review->id])
        ->assertSee('pending office receipt')->callAction('confirmReceipt', ['item_id' => $item->id])
        ->assertHasNoActionErrors()->assertSee('Received for evaluation');
    $service->receive($this->actor, $review, $item->id);
    expect($item->fresh()->received_by)->toBe($this->actor->id)
        ->and($old->product->fresh()->location->name)->toBe('Review')
        ->and($old->product->history()->where('process', 'Office receipt confirmed')->count())->toBe(1);
});

it('creates and resumes a review through Filament and restricts other workers', function () {
    [$equipment, $installation, $old, $data] = equipmentReviewFixture($this);
    $this->actingAs($this->worker);
    Filament::setCurrentPanel(Filament::getPanel('worker'));
    Livewire::test(App\Filament\Shared\Resources\EquipmentReviewResource\Pages\CreateEquipmentReview::class)
        ->set('data.customer_id', $data['customer_id'])
        ->set('data.equipment_id', $data['equipment_id'])
        ->set('data.visited_on', $data['visited_on'])
        ->call('create')->assertHasNoFormErrors();
    $review = App\Models\EquipmentReview::sole();
    $id = $review->items()->sole()->id;
    $checks = array_fill_keys(array_keys(App\Services\EquipmentReviewService::PRODUCT), ['found' => 'pass', 'final' => 'pass']);
    $page = Livewire::test(App\Filament\Shared\Resources\EquipmentReviewResource\Pages\EditEquipmentReview::class, ['record' => $review->id])
        ->assertSee($old->serial_number)
        ->fillForm(['items' => [$id => $checks], 'electrical_present' => 0])->call('save')->assertHasNoFormErrors();
    $page->assertSee('1 / 1 products reviewed')->callAction('closeReview')->assertHasNoActionErrors();
    expect($review->fresh()->closed_by)->toBe($this->worker->id);
    Livewire::test(App\Filament\Shared\Resources\EquipmentReviewResource\Pages\ViewEquipmentReview::class, ['record' => $review->id])
        ->assertSee($old->serial_number)->assertSee('1 / 1 products reviewed');
    $stranger = User::create(['name' => 'Other worker', 'email' => 'other-review-worker@example.test', 'password' => 'test'])->assignRole('Worker');
    expect(Gate::forUser($stranger)->allows('view', $review))->toBeFalse();
    expect(fn () => app(App\Services\EquipmentReviewService::class)->save($stranger, $review, ['notes' => 'Attempt']))
        ->toThrow(AuthorizationException::class);
});

it('keeps one field removal when operators concurrently request competing replacements', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('Requires independent test processes.');
    }
    [$equipment, $installation, $old, $data] = equipmentReviewFixture($this);
    $service = app(App\Services\EquipmentReviewService::class);
    $review = $service->start($this->worker, $data);
    $item = $review->items()->sole();
    $service->save($this->worker, $review, ['items' => [$item->id => ['physical' => ['found' => 'defect', 'notes' => 'Damage']]]]);
    $requests = [];
    for ($i = 0; $i < 2; $i++) {
        $replacement = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
        $requests[] = ['review' => $review->id, 'item' => $item->id, 'serial' => $replacement->serial];
    }
    runInstallationInventoryRace($requests, function (PDO $database) {
        expect((int) $database->query('select count(*) from installed_products where removed_at is null')->fetchColumn())->toBe(1);
        expect((int) $database->query('select count(*) from products where location_id = 44')->fetchColumn())->toBe(1);
        expect((int) $database->query("select count(*) from history where process = 'Field removal pending office receipt'")->fetchColumn())->toBe(1);
    });
});

function installationTeamMember(string $role = 'Manager'): User
{
    return User::create(['name' => 'Team '.$role, 'email' => $role.'@example.test', 'password' => 'test'])->assignRole($role);
}

it('creates one installation order and a distinct installation team', function ($size) {
    $ids = array_slice([$this->worker->id, $this->manager->id, installationTeamMember()->id], 0, $size);
    $record = app(InstallationService::class)->create(['worker_ids' => $ids] + $this->installationData);
    expect($record->workers->modelKeys())->toEqualCanonicalizing($ids)
        ->and($record->worker_user_id)->toBe($ids[0])
        ->and($record->inst_manager_user_id)->toBe($this->manager->id)
        ->and($this->worker->workerInstallations()->sole()->id)->toBe($record->id)
        ->and(\App\Models\WorkOrder::count())->toBe(1);
})->with([1, 2, 3]);

it('rejects invalid installation teams atomically', function ($case) {
    $ids = match ($case) {
        'none' => [],
        'admin' => [$this->actor->id],
        'duplicate' => [$this->worker->id, (string) $this->worker->id],
        'missing' => [$this->worker->id, 99999],
        'malformed' => [[1]],
    };
    expect(fn () => app(InstallationService::class)->create(['worker_ids' => $ids] + $this->installationData))
        ->toThrow(ValidationException::class);
    expect(DB::table('installation_worker')->count())->toBe(0)
        ->and(DB::table('installations')->count())->toBe(0)
        ->and(\App\Models\WorkOrder::count())->toBe(0);
})->with(['none', 'admin', 'duplicate', 'missing', 'malformed']);

it('backfills the installation team once without changing any legacy records', function () {
    $migration = require database_path('migrations/2026_12_29_120000_create_installation_worker_table.php');
    $migration->down();
    foreach (['draft', 'scheduled', 'in_progress', 'completed', 'canceled'] as $status) {
        DB::table('installations')->insert(['status' => $status] + $this->installationData);
    }
    $before = DB::table('installations')->get();
    $migration->up();
    $migration->up();
    expect(DB::table('installations')->get())->toEqual($before)
        ->and($this->worker->workerInstallations()->count())->toBe(5)
        ->and(\App\Models\WorkOrder::count())->toBe(0);
});

it('edits an installation team and rejects stale edits without replacing the work order', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $service = app(InstallationService::class);
    $record = $service->create($this->installationData);
    $params = ['record' => $record->id];
    $stale = Livewire::test(EditInstallation::class, $params);
    Livewire::test(EditInstallation::class, $params)
        ->fillForm(['worker_ids' => [$this->worker->id, $this->manager->id]])->call('save')->assertHasNoFormErrors();
    $stale->call('save')->assertHasFormErrors(['worker_ids']);
    $record->refresh();
    expect($record->workers)->toHaveCount(2);
    Livewire::test(ViewInstallation::class, $params)->assertFormSet(['worker_ids' => $record->workers->modelKeys()]);
    Livewire::test(EditInstallation::class, $params)->fillForm(['worker_ids' => [$this->manager->id]])
        ->call('save')->assertHasNoFormErrors();
    expect($record->fresh()->worker_user_id)->toBe($this->manager->id)
        ->and($record->fresh()->workers->sole()->id)->toBe($this->manager->id)
        ->and($record->fresh()->work_order_id)->toBe($record->work_order_id)
        ->and($record->fresh()->status)->toBe('draft')
        ->and(Gate::forUser($this->worker)->allows('view', $record))->toBeFalse();
});

it('shares installation team progress and serials and prevents conflicting writes', function () {
    $this->equipment->installationTemplateSteps()->create(['title' => 'Inspect', 'sort_order' => 1, 'is_required' => true]);
    $manager = installationTeamMember();
    $ids = [$this->worker->id, $manager->id, $this->manager->id];
    $record = app(InstallationService::class)->create(['worker_ids' => $ids] + $this->installationData);
    $outsider = installationTeamMember('Worker');
    expect(Gate::forUser($outsider)->allows('view', $record))->toBeFalse()
        ->and(Gate::forUser($outsider)->allows('update', $record->steps()->sole()))->toBeFalse()
        ->and($this->manager->canAccessPanel(Filament::getPanel('worker')))->toBeFalse();
    $this->actingAs($outsider);
    Filament::setCurrentPanel(Filament::getPanel('worker'));
    Livewire::test(WorkerInstallationWizard::class)->assertSet('installation', null);
    foreach (['worker' => $this->worker, 'manager' => $manager, 'customer' => $this->manager] as $panel => $member) {
        $this->actingAs($member);
        Filament::setCurrentPanel(Filament::getPanel($panel));
        Livewire::test(WorkerInstallationWizard::class)->assertSet('installation.id', $record->id);
    }
    $service = app(InstallationProductService::class);
    $product = traceProduct(null, ['assambled' => true, 'location_id' => 44, 'status_id' => 56]);
    $link = $service->register($record, $product->serial, $manager, true);
    expect($service->register($record, $product->serial, $this->worker, true)->id)->toBe($link->id)
        ->and($link->registered_by)->toBe($manager->id);
    $progress = app(InstallationProgressService::class);
    $step = $record->steps()->sole();
    $snapshot = $step->toArray();
    $progress->markStep($step, true, 'Checked', $snapshot);
    $this->actingAs($this->worker);
    expect(fn () => $progress->markStep($step, false, 'Stale', $snapshot))->toThrow(ValidationException::class);
    expect($step->fresh()->notes)->toBe('Checked')
        ->and($progress->completeIfAllDone($record, true))->toBeTrue()
        ->and($progress->completeIfAllDone($record, true))->toBeTrue()
        ->and($record->installedProducts()->sole()->serial_number)->toBe($product->serial)
        ->and(\App\Models\WorkOrder::count())->toBe(1)
        ->and(\App\Models\InvoiceEvent::where('event', 'Installation WorkOrder Completed')->sole()->user_id)->toBe($this->worker->id);
});

it('restricts installation team selection and revokes open wizard sessions', function () {
    $service = app(InstallationService::class);
    $first = $service->create($this->installationData);
    $second = $service->create($this->installationData);
    $this->actingAs($this->worker);
    Filament::setCurrentPanel(Filament::getPanel('worker'));
    $page = Livewire::withQueryParams(['installation' => $first->id])->test(WorkerInstallationWizard::class)
        ->assertSet('installation.id', $first->id)->assertSee('Installation #'.$second->id);
    $service->updateTeam($first, [$this->manager->id], [$this->worker->id]);
    $page->call('finishInstallation')->assertForbidden();
    Livewire::withQueryParams(['installation' => $first->id])->test(WorkerInstallationWizard::class)
        ->assertSet('installation', null);
    expect($first->fresh()->status)->toBe('in_progress')->and($second->fresh()->status)->toBe('draft');
});

it('keeps completed installation team timestamps and step history intact during reassignment', function () {
    $this->equipment->installationTemplateSteps()->create(['title' => 'Inspect', 'sort_order' => 1, 'is_required' => true]);
    $record = app(InstallationService::class)->create($this->installationData);
    $progress = app(InstallationProgressService::class);
    $progress->startIfNeeded($record);
    $progress->markStep($record->steps()->sole(), true, 'Original');
    $progress->completeIfAllDone($record);
    $record->update(['performed_at' => '2026-11-12 13:25:43']);
    $before = $record->steps()->sole()->getAttributes();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(EditInstallation::class, ['record' => $record->id])
        ->fillForm(['worker_ids' => [$this->manager->id]])->call('save')->assertHasNoFormErrors();
    expect($record->fresh()->performed_at->format('Y-m-d H:i:s'))->toBe('2026-11-12 13:25:43')
        ->and($record->fresh()->status)->toBe('completed')
        ->and($record->steps()->sole()->getAttributes())->toBe($before);
});
