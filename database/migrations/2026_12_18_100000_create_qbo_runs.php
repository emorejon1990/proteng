<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qbo_runs', function (Blueprint $t) {
            $t->id();
            $t->string('realm', 64);
            $t->string('entity', 16);
            $t->string('mode', 16);
            $t->string('status', 16)->default('pending');
            $t->string('active', 100)->nullable()->unique();
            $t->dateTime('checkpoint')->nullable();
            $t->dateTime('scan_from')->nullable();
            $t->unsignedBigInteger('carry_run')->nullable();
            $t->dateTime('started')->nullable();
            $t->dateTime('finished')->nullable();
            $t->dateTime('due');
            $t->unsignedInteger('position')->default(1);
            $t->boolean('discovered')->default(false);
            $t->boolean('automatic')->default(false);
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('retries')->default(0);
            $t->string('error')->nullable();
            $t->timestamps();
            $t->index(['realm', 'entity', 'status', 'id']);
        });
        Schema::create('qbo_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('qbo_runs');
            $t->string('remote', 64);
            $t->string('version', 64)->nullable();
            $t->string('action', 16)->default('read');
            $t->string('result', 16)->default('pending');
            $t->string('error')->nullable();
            $t->boolean('review')->default(false);
            $t->unsignedInteger('attempts')->default(0);
            $t->unique(['run_id', 'remote']);
            $t->index(['run_id', 'result', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qbo_entries');
        Schema::dropIfExists('qbo_runs');
    }
};
