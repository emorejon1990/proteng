<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installed_products', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable();
        });
        Schema::create('equipment_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_id')->constrained('equipment')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('technician_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('visited_on');
            $table->timestamp('closed_at')->nullable();
            $table->string('equipment_label');
            $table->boolean('electrical_present')->nullable();
            $table->boolean('sound_present')->nullable();
            $table->json('electrical_findings')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('equipment_review_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_review_id')->constrained()->restrictOnDelete();
            $table->foreignId('installed_product_id')->constrained()->restrictOnDelete();
            $table->string('serial');
            $table->string('product_model');
            $table->date('installed_on')->nullable();
            $table->json('findings')->nullable();
            $table->foreignId('replacement_installed_product_id')->nullable()->unique()->constrained('installed_products')->restrictOnDelete();
            $table->string('replacement_serial')->nullable();
            $table->foreignId('replaced_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('replaced_at')->nullable();
            $table->text('replacement_reason')->nullable();
            $table->timestamps();
            $table->unique(['equipment_review_id', 'installed_product_id'], 'equipment_review_installed_product_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Equipment Review requires a data-preserving rollback plan.');
    }
};
