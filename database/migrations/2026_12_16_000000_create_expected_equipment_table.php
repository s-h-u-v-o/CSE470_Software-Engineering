<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expected_equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_category_id')
                ->constrained('asset_categories')
                ->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('required_quantity')->default(1);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['asset_category_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expected_equipment');
    }
};