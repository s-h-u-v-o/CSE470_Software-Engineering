<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F21: vendors and their service visits. Each visit records when the vendor
     * was called, when they arrived, and how the visit ended. The scorecard is
     * computed from these rows only.
     */
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('contact')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('vendor_service_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('vendors')->cascadeOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->dateTime('called_at');
            $table->foreignId('called_by')->constrained('users');
            $table->dateTime('arrived_at')->nullable();
            $table->string('technician')->nullable();
            $table->foreignId('arrival_recorded_by')->nullable()->constrained('users');
            $table->enum('outcome', ['pending', 'resolved', 'not_resolved'])->default('pending');
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['vendor_id', 'called_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_service_logs');
        Schema::dropIfExists('vendors');
    }
};
