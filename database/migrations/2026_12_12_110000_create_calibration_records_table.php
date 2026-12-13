<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F13 dependency: the minimal calibration/safety validity surface used to
     * decide whether a PM deferral may be approved. F24 will extend this with
     * readings and certificate hashing; F13 only needs result + validity.
     */
    public function up(): void
    {
        Schema::create('calibration_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();

            // calibration or safety; both can block a deferral.
            $table->string('check_type', 20)->default('calibration');
            $table->dateTime('checked_at');
            $table->dateTime('valid_until')->nullable();
            $table->string('result', 20); // pass | fail
            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['asset_id', 'check_type', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calibration_records');
    }
};
