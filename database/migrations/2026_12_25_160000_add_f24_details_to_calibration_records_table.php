<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calibration_records', function (Blueprint $table) {
            $table->json('readings')->nullable();
            $table->string('certificate_path')->nullable();
            $table->char('certificate_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calibration_records', function (Blueprint $table) {
            $table->dropColumn(['readings', 'certificate_path', 'certificate_sha256']);
        });
    }
};
