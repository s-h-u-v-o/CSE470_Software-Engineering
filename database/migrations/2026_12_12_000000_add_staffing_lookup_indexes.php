<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operator_authorizations', function (Blueprint $table) {
            $table->index(
                ['asset_category_id', 'valid_from', 'valid_to'],
                'operator_authorizations_category_validity_index'
            );
        });

        Schema::table('roster_shifts', function (Blueprint $table) {
            $table->index(
                ['user_id', 'start_time', 'end_time'],
                'roster_shifts_user_window_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('operator_authorizations', function (Blueprint $table) {
            $table->dropIndex('operator_authorizations_category_validity_index');
        });

        Schema::table('roster_shifts', function (Blueprint $table) {
            $table->dropIndex('roster_shifts_user_window_index');
        });
    }
};
