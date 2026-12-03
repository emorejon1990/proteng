<?php

use App\Services\ProductionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $locations = DB::table('locations')->whereRaw('LOWER(TRIM(name)) = ?', ['field return'])->count();
        if ($locations > 1) {
            throw new RuntimeException('Field Return location is ambiguous.');
        }
        if ($locations === 0) {
            $stock = DB::table('locations')->find(app(ProductionCatalog::class)->id('stock_location'));
            DB::table('locations')->insert(['name' => 'Field Return', 'wh' => $stock->wh,
                'created_at' => now(), 'updated_at' => now()]);
        }
        Schema::table('installed_products', function (Blueprint $table) {
            $table->foreignId('origin_installation_id')->nullable()->constrained('installations')->restrictOnDelete();
        });
        Schema::table('equipment_review_items', function (Blueprint $table) {
            $table->timestamp('removal_confirmed_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Field returns and installation lineage require a data-preserving rollback plan.');
    }
};
