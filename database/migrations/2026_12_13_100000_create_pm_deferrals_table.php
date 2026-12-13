<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F13: PM deferral requests and their supervisor decisions.
     *
     * A deferral never edits `pm_plans.next_due_at`. It snapshots the original
     * due date and, when approved, stores a separate revised due date. The
     * original due date therefore stays reconstructable for the audit trail and
     * for the G5 gap rule.
     */
    public function up(): void
    {
        Schema::create('pm_deferrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pm_plan_id')->constrained('pm_plans')->cascadeOnDelete();

            // pending | approved | rejected
            $table->string('status', 20)->default('pending');
            $table->text('reason');

            // The plan's due date at request time. It is a snapshot, not a
            // foreign value, so a later completion cannot silently change what
            // the supervisor approved.
            $table->dateTime('original_due_at');
            $table->dateTime('requested_revised_due_at');
            $table->dateTime('approved_revised_due_at')->nullable();

            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_at');

            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_note')->nullable();

            $table->timestamps();

            $table->index(['pm_plan_id', 'status']);
            $table->index(['pm_plan_id', 'approved_revised_due_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pm_deferrals');
    }
};
