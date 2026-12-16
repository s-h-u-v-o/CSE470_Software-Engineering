<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F15: a booked PM slot (one engineer, one plan, one time interval).
     * A reschedule closes the old row and creates a new one that points back
     * to it, so the booking history is kept.
     */
    public function up(): void
    {
        Schema::create('pm_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pm_plan_id')->constrained('pm_plans')->cascadeOnDelete();
            $table->foreignId('engineer_id')->constrained('users');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->enum('status', ['booked', 'rescheduled', 'cancelled'])->default('booked');
            $table->foreignId('booked_by')->constrained('users');
            $table->foreignId('rescheduled_from_id')->nullable()->constrained('pm_bookings')->nullOnDelete();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('close_reason')->nullable();
            $table->timestamps();
            $table->index(['engineer_id', 'status', 'starts_at']);
            $table->index(['pm_plan_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pm_bookings');
    }
};
