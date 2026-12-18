<?php

use App\Filament\Admin\Pages\QuickBooksSync;
use App\Jobs\QboBatch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\QuickbooksToken;
use App\Models\User;
use App\Services\QboEngine;
use App\Services\QboScheduler;
use App\Services\QuickBooksSyncLock;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

require_once __DIR__.'/../Support/ProductionDatabase.php';
require_once __DIR__.'/../Support/InvoiceDatabase.php';
uses(TestCase::class);

beforeEach(function () {
    setupTraceabilityDatabase();
    invoiceIntegrationUp();
    foreach (['2025_12_08_161529_create_quickbooks_tokens_table', '2026_10_27_120000_create_invoice_sync_sessions_table', '2026_12_18_100000_create_qbo_runs'] as $name) {
        (require database_path("migrations/$name.php"))->up();
    }
    config(['services.quickbooks.env' => 'sandbox', 'services.quickbooks.client_id' => 'fixture', 'services.quickbooks.client_secret' => 'fixture', 'qbo.realm' => '123', 'qbo.batch' => 2, 'cache.default' => 'array']);
    Cache::flush();
    $this->realQueue = Queue::getFacadeRoot();
    Queue::fake();
    Http::preventStrayRequests();
    QuickbooksToken::create(['realm_id' => '123', 'access_token' => 'fake', 'refresh_token' => 'fake']);
    Cache::put('quickbooks.valid.'.hash('sha256', 'fake'), true, 86400);
    $this->engine = app(QboEngine::class);
    $this->seq = Http::sequence();
    Http::fake(['sandbox-quickbooks.api.intuit.com/*' => $this->seq]);
    $this->customer = ['Id' => '10', 'DisplayName' => 'Original', 'Active' => true];
    $this->full = function () {
        $this->seq->push(['QueryResponse' => ['Customer' => [['Id' => '10']]]])->push(['Customer' => $this->customer]);
        $id = $this->engine->enqueue('Customer');
        $this->engine->step($id);
        $this->engine->step($id);
        expect(DB::table('qbo_runs')->find($id)->status)->toBe('completed');

        return $id;
    };
});
afterEach(fn () => DB::disconnect('sqlite'));

it('persists database jobs, recovers a lost continuation and accepts duplicate delivery', function () {
    (require database_path('migrations/0001_01_01_000002_create_jobs_table.php'))->up();
    Queue::swap($this->realQueue);
    config(['queue.connections.database.connection' => 'sqlite', 'qbo.enabled' => false]);
    $this->seq->push(['QueryResponse' => ['Customer' => [['Id' => '10']]]])->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Customer');
    $queue = Queue::connection('database');
    $job = $queue->pop('quickbooks');
    $job->fire();
    expect(DB::table('qbo_entries')->value('result'))->toBe('pending');
    $queue->pop('quickbooks')->delete();
    $this->travel(6)->minutes();
    app(QboScheduler::class)($this->engine);
    $queue->pop('quickbooks')->fire();
    $this->engine->step($run);
    expect(Customer::count())->toBe(1)->and($this->engine->latest('Customer')->id)->toBe($run);
    Http::assertSentCount(2);
});

it('keeps polling after a bad initial record and repairs it on manual retry', function () {
    $this->seq->push(['QueryResponse' => ['Customer' => [['Id' => '9', 'SyncToken' => '1']]]])->push(['Customer' => ['Id' => '9']]);
    $run = $this->engine->enqueue('Customer');
    $this->engine->step($run);
    $this->engine->step($run);
    $this->travel(31)->minutes();
    $this->seq->push(qboChanges([['Id' => '10']]))->push(['Customer' => $this->customer]);
    $next = $this->engine->enqueue('Customer', scheduled: true);
    $this->engine->step($next);
    $this->engine->step($next);
    expect(Customer::count())->toBe(1)->and($this->engine->latest('Customer'))->toBeNull();
    $this->seq->push(qboChanges([]))->push(['Customer' => ['Id' => '9', 'DisplayName' => 'Repaired']]);
    $retry = $this->engine->retry('Customer');
    $this->engine->step($retry);
    $this->engine->step($retry);
    expect(Customer::count())->toBe(2)->and($this->engine->latest('Customer')->id)->toBe($retry);
});

it('imports invoice dependencies and preserves operations through void and deletion', function () {
    foreach (['2026_01_08_142455_create_installed_products_table', '2026_12_03_100000_create_equipment_reviews'] as $name) {
        (require database_path("migrations/$name.php"))->up();
    }
    $payload = ['Id' => '500', 'DocNumber' => '0005', 'CustomerRef' => ['value' => '10'], 'TotalAmt' => 10, 'Balance' => 10, 'TxnDate' => '2026-10-27',
        'Line' => [['Id' => '1', 'Amount' => 10, 'DetailType' => 'SalesItemLineDetail', 'SalesItemLineDetail' => ['ItemRef' => ['value' => '100'], 'Qty' => 1]]]];
    $items = function () {
        $this->seq->push(['Item' => ['Id' => '100', 'Name' => 'Model C', 'Type' => 'Inventory', 'ParentRef' => ['value' => '900']]])
            ->push(['Item' => ['Id' => '900', 'Type' => 'Category', 'Name' => 'Product']]);
    };
    $this->seq->push(['QueryResponse' => ['Invoice' => [['Id' => '500']]]])->push(['Invoice' => $payload]);
    $items();
    $this->seq->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Invoice');
    $this->engine->step($run);
    $this->engine->step($run);
    expect(DB::table('qbo_entries')->value('result'))->toBe('created');
    $invoice = Invoice::firstOrFail();
    expect($invoice->lines()->first()->asset_id)->not->toBeNull();
    $order = traceOrder(23);
    traceProduct($order);
    $invoice->update(['work_order_id' => $order->id, 'operation_type' => 'distribution', 'operation_status' => 'created', 'operation_snapshot' => ['requirements' => [], 'customer_quickbooks_id' => '10']]);
    $equipment = DB::table('equipment')->insertGetId(['brand' => 'Brand', 'model' => 'Model', 'company' => 'Test']);
    $link = ['customer_id' => $invoice->customer_id, 'equipment_id' => $equipment];
    DB::table('installations')->insert($link + ['inst_manager_user_id' => 1, 'worker_user_id' => 1]);
    DB::table('equipment_reviews')->insert($link + ['invoice_id' => $invoice->id, 'technician_id' => 1, 'visited_on' => '2026-12-01', 'equipment_label' => 'Test']);
    $snapshot = fn () => collect(['work_orders', 'equipment', 'products', 'installations', 'equipment_reviews', 'asset', 'serial'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()])->all();
    $before = $snapshot();
    $this->seq->push(['Invoice' => ['PrivateNote' => 'Voided', 'TotalAmt' => 0, 'Balance' => 0] + $payload]);
    $items();
    $this->engine->step($this->engine->enqueue('Invoice', id: '500'));
    expect($invoice->fresh()->status)->toBe('void')->and($invoice->fresh()->operation_status)->toBe('sync_conflict');
    $this->seq->push(['CDCResponse' => [['QueryResponse' => [['Invoice' => [['Id' => '500', 'status' => 'Deleted']]]]]]]);
    $run = $this->engine->enqueue('Invoice');
    $this->engine->step($run);
    $this->engine->step($run);
    expect($snapshot())->toBe($before)->and($invoice->fresh()->work_order_id)->toBe($order->id)->and($invoice->fresh()->sync_error)->toBe('deleted');
});

it('queues admin controls without browser imports and denies non-admins', function () {
    config(['permission.cache.store' => 'array']);
    app(PermissionRegistrar::class)->initializeCache();
    Role::create(['name' => 'Admin', 'guard_name' => 'web']);
    $user = User::findOrFail(1);
    $this->actingAs($user);
    $page = QuickBooksSync::class;
    expect($page::canAccess())->toBeFalse();
    $user->assignRole('Admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test($page)->callAction('syncAll')->assertSee('3 active runs')->assertSee('pending');
    Queue::assertPushed(QboBatch::class, 3);
    Http::assertNothingSent();
});

function qboChanges(array $rows): array
{
    return ['CDCResponse' => [['QueryResponse' => [['Customer' => $rows]]]]];
}

it('imports an initial page, restarts, deduplicates CDC, updates and retains tombstones', function () {
    $id = ($this->full)();
    expect(Customer::count())->toBe(1);
    $this->travel(6)->minutes();
    $this->seq->push(qboChanges([['Id' => '10'], ['Id' => '10']]))->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Customer');
    expect($this->engine->enqueue('Customer'))->toBeNull();
    $this->engine->step($run);
    expect($this->engine->latest('Customer')->id)->toBe($id);
    (new QboBatch($run))->handle(app(QboEngine::class));
    expect(DB::table('qbo_entries')->where('run_id', $run)->pluck('result')->all())->toBe(['unchanged']);
    $this->seq->push(qboChanges([['Id' => '10']]))->push(['Customer' => ['Id' => '10', 'DisplayName' => 'Changed', 'Active' => false]]);
    $run = $this->engine->enqueue('Customer');
    $this->engine->step($run);
    $this->engine->step($run);
    expect(Customer::first()->display_name)->toBe('Changed')->and((bool) Customer::first()->active)->toBeFalse();
    $this->seq->push(qboChanges([['Id' => '10', 'status' => 'Deleted']]));
    $run = $this->engine->enqueue('Customer');
    $this->engine->step($run);
    $this->engine->step($run);
    expect(Customer::count())->toBe(1)->and(DB::table('qbo_entries')->latest('id')->value('result'))->toBe('deleted');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/cdc?') && $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer fake'));
});

it('uses a full reconciliation when CDC has expired and flags missing records', function () {
    ($this->full)();
    $this->travel(31)->days();
    Cache::put('quickbooks.valid.'.hash('sha256', 'fake'), true, 86400);
    $this->seq->push(['QueryResponse' => []]);
    $run = $this->engine->enqueue('Customer');
    $this->engine->step($run);
    $this->engine->step($run);
    expect(DB::table('qbo_runs')->find($run)->mode)->toBe('full')->and(DB::table('qbo_entries')->latest('id')->value('result'))->toBe('missing')->and(Customer::count())->toBe(1);
});

it('refuses to confirm a saturated or malformed CDC response', function ($saturated) {
    $base = ($this->full)();
    $this->seq->push($saturated ? qboChanges(array_fill(0, 1000, ['Id' => '1'])) : []);
    if ($saturated) {
        $this->seq->push(qboChanges([]));
    }
    $run = $this->engine->enqueue('Customer');
    $this->engine->step($run);
    expect(DB::table('qbo_runs')->find($run)->error)->toBe('coverage')->and($this->engine->latest('Customer')->id)->toBe($base);
    Http::assertSentCount($saturated ? 4 : 3);
})->with([true, false]);

it('retries transient reads with delay and keeps the checkpoint independent', function ($code, $reason) {
    if (! $code) {
        $this->seq->pushFailedConnection('timed out');
    } else {
        $this->seq->push([], $code);
    }
    $this->seq->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Customer', id: '10');
    $this->engine->step($run);
    $state = DB::table('qbo_runs')->find($run);
    expect($state->error)->toBe($reason)->and($state->retries)->toBe(1)->and($state->due)->toBeGreaterThan(now()->toDateTimeString());
    $this->travel(2)->minutes();
    $this->engine->step($run);
    expect(Customer::count())->toBe(1)->and($this->engine->latest('Customer'))->toBeNull();
})->with([[429, 'rate'], [503, 'upstream'], [408, 'upstream'], [0, 'timeout']]);

it('isolates invalid data and resumes the outstanding page', function () {
    $this->seq->push(['QueryResponse' => ['Customer' => [['Id' => '9'], ['Id' => '10']]]])->push(['QueryResponse' => []])->push(['Customer' => ['Id' => '9']])->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Customer');
    foreach (range(1, 3) as $step) {
        app(QboEngine::class)->step($run);
    }
    expect(DB::table('qbo_runs')->find($run)->status)->toBe('partial')->and(Customer::count())->toBe(1)->and($this->engine->latest('Customer'))->toBeNull();
    expect($this->engine->retry('Customer'))->toBeInt();
});

it('rejects company changes and concurrent locks', function () {
    $run = $this->engine->enqueue('Customer');
    $lock = Cache::lock(QuickBooksSyncLock::KEY, 120);
    $lock->get();
    expect(fn () => $this->engine->step($run))->toThrow(RuntimeException::class);
    $lock->release();
    QuickbooksToken::query()->update(['realm_id' => '456']);
    $this->engine->step($run);
    expect(DB::table('qbo_runs')->find($run)->status)->toBe('failed');
    Http::assertNothingSent();
});

it('stops on forbidden OAuth and redacts failure details', function () {
    $this->seq->push(['Fault' => ['message' => 'secret-fixture']], 403);
    $run = $this->engine->enqueue('Item', id: '100');
    $this->engine->step($run);
    $state = DB::table('qbo_runs')->find($run);
    expect($state->status)->toBe('failed')->and($state->error)->toBe('oauth')
        ->and(Cache::has('quickbooks.valid.'.hash('sha256', 'fake')))->toBeFalse();
    Http::assertSentCount(1);
});

it('caps connection retries and processes the next customer', function () {
    $this->seq->push(['QueryResponse' => ['Customer' => [['Id' => '9'], ['Id' => '10']]]])->push(['QueryResponse' => []]);
    for ($i = 0; $i < 5; $i++) {
        $this->seq->pushFailedConnection('disconnected');
    }
    $this->seq->push(['Customer' => $this->customer]);
    $run = $this->engine->enqueue('Customer');
    for ($i = 0; $i < 7; $i++) {
        $this->engine->step($run);
        $this->travel(5)->minutes();
    }
    expect(DB::table('qbo_runs')->find($run)->status)->toBe('partial')
        ->and(DB::table('qbo_entries')->where('remote', '9')->value('error'))->toBe('transport')
        ->and(Customer::count())->toBe(1);
});

it('updates the inventory catalog without changing physical weight or serials', function () {
    DB::table('asset')->where('id', 31)->update(['quickbooks_id' => '100']);
    $product = traceProduct();
    $this->seq->push(['Item' => ['Id' => '100', 'Type' => 'Inventory', 'Active' => false, 'Name' => 'Inactive']]);
    $this->engine->step($this->engine->enqueue('Item', id: '100'));
    $asset = DB::table('asset')->find(31);
    expect((bool) $asset->quickbooks_active)->toBeFalse()->and($asset->name)->toBe('Inactive')
        ->and((int) $asset->weight)->toBe(2500)->and($product->fresh()->serial)->toBe($product->serial);
});

it('rolls back an import on lock loss', function () {
    $this->seq->pushResponse(function () {
        Cache::lock(QuickBooksSyncLock::KEY)->forceRelease();

        return Http::response(['Customer' => $this->customer]);
    });
    $run = $this->engine->enqueue('Customer', id: '10');
    expect(fn () => $this->engine->step($run))->toThrow(RuntimeException::class);
    expect(Customer::count())->toBe(0)->and(DB::table('qbo_entries')->value('result'))->toBe('pending');
});

it('keeps automatic dispatch off by default and queues only once when enabled', function () {
    config(['qbo.enabled' => false]);
    $tick = app(QboScheduler::class);
    $tick($this->engine);
    Queue::assertNothingPushed();
    config(['qbo.enabled' => true]);
    $tick($this->engine);
    $tick($this->engine);
    Queue::assertPushed(QboBatch::class, 3);
    expect(DB::table('qbo_runs')->orderBy('id')->pluck('entity')->all())->toBe(['Customer', 'Item', 'Invoice']);
});
