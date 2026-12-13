<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F12: preventive-maintenance plans and their immutable interval versions.
     */
    public function up(): void
    {
        Schema::create('pm_plans', function (Blueprint $table) {
            $table->id();

            // A plan targets exactly one asset or one asset category. The
            // service layer and the model enforce that XOR; both columns stay
            // nullable so either target type is representable.
            $table->foreignId('asset_id')->nullable()->constrained('assets')->cascadeOnDelete();
            $table->foreignId('asset_category_id')->nullable()->constrained('asset_categories')->cascadeOnDelete();

            $table->string('name');
            $table->boolean('is_active')->default(true);

            // last_completed_at is the last recorded PM, next_due_at is the
            // derived snapshot and due_version_id records which interval
            // version produced it. Due dates are never rewritten by a later
            // interval change.
            $table->dateTime('last_completed_at')->nullable();
            $table->dateTime('next_due_at')->nullable();
            $table->unsignedBigInteger('due_version_id')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('next_due_at');
            $table->index('due_version_id');
        });

        Schema::create('pm_plan_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pm_plan_id')->constrained('pm_plans')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->unsignedInteger('interval_days');
            $table->dateTime('effective_from');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['pm_plan_id', 'version_number']);
            $table->index(['pm_plan_id', 'effective_from']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pm_plan_versions');
        Schema::dropIfExists('pm_plans');
    }
};
