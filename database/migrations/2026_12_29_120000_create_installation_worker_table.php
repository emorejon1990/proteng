<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('installation_worker')) {
            Schema::create('installation_worker', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->foreignId('installation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->primary(['installation_id', 'user_id']);
                $table->index(['user_id', 'installation_id']);
            });
        }

        DB::table('installation_worker')->insertUsing(['installation_id', 'user_id'],
            DB::table('installations as i')->select('i.id', 'i.worker_user_id')
                ->whereNotNull('i.worker_user_id')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('installation_worker as w')
                    ->whereColumn('w.installation_id', 'i.id')));
    }

    public function down(): void
    {
        if (DB::table('installation_worker as w')->join('installations as i', 'i.id', '=', 'w.installation_id')
            ->whereColumn('w.user_id', '!=', 'i.worker_user_id')->exists()) {
            throw new RuntimeException('Rollback would discard installation team members.');
        }
        Schema::dropIfExists('installation_worker');
    }
};
