<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F14: scheduling inputs on PM plans.
     *
     * Duration and criticality weight are needed by the weighted-tardiness
     * scheduler. Defaults keep existing plans valid.
     */
    public function up(): void
    {
        Schema::table('pm_plans', function (Blueprint $table) {
            $table->unsignedInteger('duration_minutes')->default(60)->after('name');
            $table->unsignedInteger('criticality_weight')->default(1)->after('duration_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('pm_plans', function (Blueprint $table) {
            $table->dropColumn(['duration_minutes', 'criticality_weight']);
        });
    }
};
