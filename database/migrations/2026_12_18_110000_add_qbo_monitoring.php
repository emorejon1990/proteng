<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qbo_entries', function (Blueprint $table) {
            $table->string('operation', 32)->nullable();
        });
        Schema::create('qbo_incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('qbo_runs');
            $table->string('remote', 64)->nullable();
            $table->string('reason', 40);
            $table->dateTime('occurred');
            $table->dateTime('retry_at')->nullable();
            $table->index(['run_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qbo_incidents');
        Schema::table('qbo_entries', fn (Blueprint $table) => $table->dropColumn('operation'));
    }
};
