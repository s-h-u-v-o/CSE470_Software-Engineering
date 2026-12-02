<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F19: one row per (ticket, SLA clock, chain level). The unique key stops two
     * sweeps from recording the same escalation twice.
     */
    public function up(): void
    {
        Schema::create('ticket_escalations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->enum('clock', ['response', 'resolution']);
            $table->unsignedTinyInteger('level');
            $table->string('to_role', 40);
            $table->unsignedInteger('elapsed_minutes');
            $table->unsignedInteger('target_minutes');
            $table->timestamp('escalated_at')->useCurrent();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users');
            $table->text('acknowledgement_note')->nullable();
            $table->timestamps();
            $table->unique(['ticket_id', 'clock', 'level']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_escalations');
    }
};
