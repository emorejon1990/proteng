<?php

use App\Filament\Shared\Resources\InstallationResource\Pages\CreateInstallation;
use App\Filament\Shared\Resources\WorkOrderResource\Pages\ViewWorkOrder;
use App\Models\Customer;
use App\Models\Installation;
use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\InstallationProgressService;
use App\Services\InstallationService;
use App\Services\InvoiceClassificationService;
use App\Services\InvoiceSyncService;
use App\Services\QuickBooksReadGateway;
use App\Services\QuickBooksService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

require_once __DIR__.'/../Support/ProductionDatabase.php';
require_once __DIR__.'/../Support/InvoiceDatabase.php';
uses(TestCase::class);

beforeEach(function () {
    setupTraceabilityDatabase();
    invoiceIntegrationUp();
    config(['permission.cache.store' => 'array', 'production.catalog_ids' => []]);
    app(PermissionRegistrar::class)->initializeCache();
    foreach (['Admin', 'Manager', 'Worker', 'Inst_Manager', 'Customer'] as $role) {
        Role::create(['name' => $role, 'guard_name' => 'web']);
    }
    $this->actor = User::findOrFail(1)->assignRole('Admin');
    $this->actingAs($this->actor);
    $manager = User::create(['name' => 'Installer', 'email' => 'installer@test.test', 'password' => 'test'])->assignRole('Inst_Manager');
    $worker = User::create(['name' => 'Worker', 'email' => 'worker@test.test', 'password' => 'test'])->assignRole('Worker');
    DB::table('wo_status')->insert([['id' => 13, 'name' => 'inProcess'], ['id' => 16, 'name' => 'Ready']]);
    Customer::create(['quickbooks_id' => '10', 'display_name' => 'Buyer']);
    $equipment = DB::table('equipment')->insertGetId(['brand' => 'Test', 'model' => 'Model', 'company' => 'PROTENG']);
    DB::table('equipment_installation_steps')->insert(['equipment_id' => $equipment, 'title' => 'Inspect', 'sort_order' => 1, 'is_required' => true]);
    $this->data = ['customer_id' => Customer::first()->id, 'equipment_id' => $equipment,
        'inst_manager_user_id' => $manager->id, 'worker_user_id' => $worker->id, 'status' => 'draft'];
    DB::table('asset')->where('id', 31)->update(['quickbooks_id' => '100']);
    Http::preventStrayRequests();
    $qb = Mockery::mock(QuickBooksService::class);
    $qb->shouldNotReceive('ds');
    $this->instance(QuickBooksService::class, $qb);
    $gateway = Mockery::mock(QuickBooksReadGateway::class);
    $gateway->shouldReceive('realm')->andReturn('test-realm');
    $gateway->shouldReceive('find')->with('Item', '100')->andReturn(['Id' => '100', 'Type' => 'Inventory', 'ParentRef' => '222']);
    $gateway->shouldReceive('find')->with('Item', '222')->andReturn(['Id' => '222', 'Type' => 'Category', 'Name' => 'Product']);
    $gateway->shouldNotReceive('page');
    $this->instance(QuickBooksReadGateway::class, $gateway);
});

afterEach(fn () => DB::disconnect('sqlite'));

function retrospectiveInvoice(string $id = '500', array $overrides = []): Invoice
{
    return app(InvoiceSyncService::class)->import(array_replace(['Id' => $id, 'DocNumber' => '1600', 'TotalAmt' => 100,
        'Balance' => 100, 'TxnDate' => '2026-10-27', 'CustomerRef' => '10',
        'Line' => [['Id' => '1', 'Amount' => 100, 'DetailType' => 'SalesItemLineDetail',
            'SalesItemLineDetail' => ['ItemRef' => '100', 'Qty' => 2]]]], $overrides), 'test-realm');
}

it('creates one WI order with the same customer and no Invoice and safely repeats ensureWorkOrder', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $order = $installation->workOrder;
    expect($order->name)->toStartWith('WI')->and($order->isInstallationOrder())->toBeTrue()
        ->and($order->status_id)->toBe(11)->and($order->customer_quickbooks_id)->toBe('10')
        ->and($installation->invoice)->toBeNull()->and($installation->steps()->count())->toBe(1)
        ->and($installation->assignment()->count())->toBe(1);
    app(InstallationService::class)->ensureWorkOrder($installation);
    app(InstallationService::class)->ensureWorkOrder($installation->fresh());
    expect(WorkOrder::count())->toBe(1)->and(Invoice::count())->toBe(0)
        ->and(InvoiceEvent::where('event', 'Installation WorkOrder Created')->count())->toBe(1);
});

it('rolls back both records assignment and events when creation fails', function () {
    DB::statement('CREATE TRIGGER fail_installation_steps BEFORE INSERT ON installation_steps BEGIN SELECT RAISE(ABORT, "test failure"); END');
    expect(fn () => app(InstallationService::class)->create($this->data))->toThrow(QueryException::class);
    expect(Installation::count())->toBe(0)->and(WorkOrder::count())->toBe(0)
        ->and(DB::table('installation_assignments')->count())->toBe(0)->and(InvoiceEvent::count())->toBe(0);
});

it('moves New to inProcess to Ready without invoices products or duplicate completion events', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $progress = app(InstallationProgressService::class);
    $progress->startIfNeeded($installation);
    expect($installation->status)->toBe('in_progress')->and($installation->workOrder->status_id)->toBe(13);
    expect($progress->completeIfAllDone($installation))->toBeFalse();
    $progress->markStep($installation->steps()->first(), true, 'Done');
    expect($progress->completeIfAllDone($installation))->toBeTrue()
        ->and($installation->status)->toBe('completed')->and($installation->workOrder->status_id)->toBe(16);
    $performed = $installation->performed_at->toISOString();
    $progress->completeIfAllDone($installation);
    $progress->startIfNeeded($installation);
    expect($installation->fresh()->performed_at->toISOString())->toBe($performed)
        ->and(InvoiceEvent::where('event', 'Installation WorkOrder Completed')->count())->toBe(1)
        ->and(InvoiceEvent::where('event', 'Installation WorkOrder Started')->count())->toBe(1)
        ->and(DB::table('products')->count())->toBe(0)->and(Invoice::count())->toBe(0);
});

it('leaves historical installations without Work Orders compatible and does not backfill them', function () {
    $installation = Installation::create($this->data + ['customer_quickbooks_id' => '10']);
    $progress = app(InstallationProgressService::class);
    $progress->startIfNeeded($installation);
    expect($progress->completeIfAllDone($installation))->toBeTrue()
        ->and($installation->work_order_id)->toBeNull()->and(WorkOrder::count())->toBe(0);
});

it('links a completed installation for authorized roles preserving operational records', function ($role) {
    $this->actor->syncRoles($role);
    $installation = app(InstallationService::class)->create($this->data);
    $installation->steps()->update(['is_done' => true]);
    app(InstallationProgressService::class)->completeIfAllDone($installation);
    $invoice = retrospectiveInvoice();
    $before = $installation->getRawOriginal();
    $order = $installation->workOrder->getRawOriginal();
    $steps = $installation->steps()->get()->map->getRawOriginal()->all();
    $assigned = app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor);
    $retry = app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor);
    expect($retry->getRawOriginal())->toBe($assigned->getRawOriginal())
        ->and($invoice->events()->where('event', 'Invoice Assigned to Existing Installation')->count())->toBe(1);
    expect($assigned->work_order_id)->toBe($installation->work_order_id)->and($assigned->quickbooks_id)->toBe('500')
        ->and($assigned->realm_id)->toBe('test-realm')->and($assigned->operation_snapshot['link_mode'])->toBe('existing_installation')
        ->and($installation->fresh()->getRawOriginal())->toBe($before)->and($installation->workOrder->fresh()->getRawOriginal())->toBe($order)
        ->and($installation->steps()->get()->map->getRawOriginal()->all())->toBe($steps)
        ->and($installation->invoice->id)->toBe($invoice->id)->and(WorkOrder::count())->toBe(1)
        ->and(DB::table('wo_ass')->count())->toBe(0);
})->with(['Admin', 'Manager']);

it('rejects Worker and installation manager assignment', function ($role) {
    $installation = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice();
    $this->actor->syncRoles($role);
    expect(fn () => app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor))->toThrow(HttpException::class);
    expect($invoice->fresh()->work_order_id)->toBeNull();
})->with(['Worker', 'Inst_Manager']);

it('rejects other customers sync errors void invoices and reused links', function ($case) {
    $installation = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice();
    if ($case === 'customer') {
        $customer = Customer::create(['quickbooks_id' => '20', 'display_name' => 'Other']);
        $invoice->update(['customer_id' => $customer->id]);
    } elseif ($case === 'void') {
        $invoice->update(['status' => 'void']);
    } elseif ($case === 'sync') {
        $invoice->update(['sync_status' => 'failed', 'sync_error' => 'Review']);
    } elseif ($case === 'review') {
        $invoice->update(['operation_status' => 'requires_review']);
    } elseif ($case === 'used_invoice') {
        $other = app(InstallationService::class)->create($this->data);
        app(InvoiceClassificationService::class)->assignToInstallation($other->work_order_id, $invoice->id, $this->actor);
    } else {
        $previous = retrospectiveInvoice('501');
        app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $previous->id, $this->actor);
    }
    expect(fn () => app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor))->toThrow(ValidationException::class);
})->with(['customer', 'void', 'sync', 'review', 'used_invoice', 'used_order']);

it('preserves the link snapshot and completed installation through repeated and accounting-only imports', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $installation->steps()->update(['is_done' => true]);
    app(InstallationProgressService::class)->completeIfAllDone($installation);
    $invoice = retrospectiveInvoice();
    $linked = app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor);
    $snapshot = $linked->operation_snapshot;
    $before = $installation->fresh()->getRawOriginal();
    $unchanged = retrospectiveInvoice();
    $paid = retrospectiveInvoice(overrides: ['Balance' => 0]);
    expect($unchanged->work_order_id)->toBe($installation->work_order_id)->and($paid->work_order_id)->toBe($installation->work_order_id)
        ->and($paid->operation_status)->toBe('created')->and($paid->operation_snapshot)->toBe($snapshot)
        ->and($installation->fresh()->getRawOriginal())->toBe($before)->and($installation->workOrder->status_id)->toBe(16);
});

it('keeps Distribution classification independent and does not create Installation records', function () {
    $invoice = retrospectiveInvoice();
    $order = app(InvoiceClassificationService::class)->classify($invoice->id, 'distribution', $this->actor);
    expect($order->type_id)->toBe(23)->and($order->name)->toStartWith('WD')->and(Installation::count())->toBe(0)
        ->and($order->workOrderAssets()->pluck('quantity', 'asset_id')->all())->toBe([31 => 2]);
});

it('creates through the existing Installations form without duplicating steps', function () {
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    Livewire\Livewire::test(CreateInstallation::class)
        ->fillForm(['worker_ids' => [$this->data['worker_user_id']]] + $this->data)->call('create')->assertHasNoFormErrors();
    $installation = Installation::sole();
    expect(WorkOrder::count())->toBe(1)->and($installation->workOrder->name)->toStartWith('WI')
        ->and($installation->steps()->count())->toBe(1)->and($installation->assignment()->count())->toBe(1)
        ->and(Invoice::count())->toBe(0);
});

it('assigns from the existing Work Order detail action and hides a second assignment', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice();
    $missingMapping = retrospectiveInvoice('501');
    $missingMapping->lines()->update(['asset_id' => null]);
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    $page = Livewire\Livewire::test(ViewWorkOrder::class, ['record' => $installation->work_order_id])
        ->assertActionVisible('assignInvoice')->mountAction('assignInvoice');
    $results = $page->instance()->getFormSelectSearchResults('mountedActionsData.0.invoice_id', '1600');
    expect(array_column($results, 'value'))->toBe([(string) $invoice->id]);
    $page->setActionData(['invoice_id' => $invoice->id])->callMountedAction()
        ->assertHasNoActionErrors()->assertActionHidden('assignInvoice')->assertSee('1600');
    expect($invoice->fresh()->work_order_id)->toBe($installation->work_order_id);
});

it('enforces unique links at database level as well as service row locks', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice();
    app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor);
    $other = retrospectiveInvoice('501');
    expect(fn () => $other->update(['work_order_id' => $installation->work_order_id]))->toThrow(QueryException::class);
    expect(fn () => Installation::create($this->data + ['work_order_id' => $installation->work_order_id]))->toThrow(QueryException::class);
    expect(WorkOrder::count())->toBe(1)->and(Installation::count())->toBe(1);
});

it('rolls back completion if its audit event cannot be recorded', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $installation->steps()->update(['is_done' => true]);
    DB::statement("CREATE TRIGGER fail_completion BEFORE INSERT ON invoice_events WHEN NEW.event = 'Installation WorkOrder Completed' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
    expect(fn () => app(InstallationProgressService::class)->completeIfAllDone($installation))->toThrow(QueryException::class);
    expect($installation->fresh()->status)->toBe('draft')->and($installation->workOrder->status_id)->toBe(11);
});

it('links an already paid imported Product invoice without creating an operation', function () {
    $installation = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice(overrides: ['Balance' => 0]);
    $assigned = app(InvoiceClassificationService::class)->assignToInstallation($installation->work_order_id, $invoice->id, $this->actor);
    expect($assigned->status)->toBe('paid')->and($assigned->work_order_id)->toBe($installation->work_order_id)
        ->and(WorkOrder::count())->toBe(1)->and(DB::table('wo_ass')->count())->toBe(0);
});

it('allows only one of two concurrent Work Orders to assign the same imported invoice', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('Requires independent PHP processes.');
    }
    $first = app(InstallationService::class)->create($this->data);
    $second = app(InstallationService::class)->create($this->data);
    $invoice = retrospectiveInvoice();
    $file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'proteng-invoice-test-'.bin2hex(random_bytes(12)).'.sqlite';
    $workers = [];
    try {
        DB::statement('VACUUM INTO ?', [$file]);
        $connection = ['driver' => 'sqlite', 'database' => $file, 'foreign_key_constraints' => true, 'busy_timeout' => 5000];
        foreach ([$first, $second] as $installation) {
            $process = proc_open([PHP_BINARY, base_path('tests/Support/invoice-concurrency-worker.php')],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) {
                throw new RuntimeException('Unable to start an isolated worker.');
            }
            $workers[] = [$process, $pipes];
            fwrite($pipes[0], json_encode(['connection' => $connection, 'invoice' => $invoice->id,
                'order' => $installation->work_order_id], JSON_THROW_ON_ERROR)."\n");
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
        expect((int) $database->query('select work_order_id from invoices')->fetchColumn())
            ->toBeIn([$first->work_order_id, $second->work_order_id]);
        expect((int) $database->query("select count(*) from invoice_events where event = 'Invoice Assigned to Existing Installation'")->fetchColumn())->toBe(1);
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
});

it('enforces the same catalog readiness in direct and invoice installation creation', function () {
    foreach (['2025_10_20_140936_create_manuals_table.php',
        '2026_11_27_120000_create_equipment_catalog_and_ownership.php',
        '2026_11_27_121000_backfill_equipment_catalog.php'] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }

    $equipment = App\Models\Equipment::findOrFail($this->data['equipment_id']);
    $model = $equipment->catalogModel;
    $invoice = retrospectiveInvoice();
    $classification = app(InvoiceClassificationService::class);
    $installation = app(InstallationService::class);
    $assertBlocked = function (string $reason) use ($classification, $installation, $invoice) {
        expect(fn () => $installation->create($this->data))->toThrow(ValidationException::class, $reason);
        expect(fn () => $classification->classify($invoice->id, 'installation', $this->actor, $this->data))
            ->toThrow(ValidationException::class, $reason);
        expect(WorkOrder::count())->toBe(0)->and(Installation::count())->toBe(0)->and($invoice->fresh()->work_order_id)->toBeNull();
    };

    $assertBlocked('Assign an owner');
    $other = Customer::create(['quickbooks_id' => '42', 'display_name' => 'Other']);
    $equipment->update(['customer_id' => $other->id]);
    $assertBlocked('Select the current owner');
    $equipment->update(['customer_id' => $invoice->customer_id, 'equipment_model_id' => null]);
    $assertBlocked('Review the equipment model');
    $equipment->update(['equipment_model_id' => $model->id]);
    $model->update(['guide_needs_review' => true]);
    $assertBlocked('Review the equipment model');
    $model->update(['guide_needs_review' => false]);
    $model->templateSteps()->delete();
    $assertBlocked('Configure at least one installation step');

    $model->templateSteps()->create(['title' => 'Approved guide']);
    $direct = $installation->create($this->data);
    $linked = $classification->classify($invoice->id, 'installation', $this->actor, $this->data)->installation;
    expect($direct->steps()->sole()->title)->toBe('Approved guide')
        ->and($linked->steps()->sole()->title)->toBe('Approved guide');
    $direct->steps()->update(['is_done' => true]);
    $linked->steps()->update(['is_done' => true]);
    app(InstallationProgressService::class)->completeIfAllDone($direct);
    app(InstallationProgressService::class)->completeIfAllDone($linked);
    app(App\Services\EquipmentOwnershipService::class)->transfer($equipment, $other->id, $this->actor);
    expect($linked->fresh()->customer_id)->toBe($invoice->customer_id)
        ->and($invoice->fresh()->customer_id)->toBe($linked->customer_id)
        ->and($invoice->fresh()->work_order_id)->toBe($linked->work_order_id);
});
