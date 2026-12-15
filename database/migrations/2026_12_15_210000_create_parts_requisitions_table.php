<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** F20: spare-parts requisition linked to a maintenance ticket. */
    public function up(): void
    {
        Schema::create('parts_requisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->string('part_name');
            $table->string('part_number', 100)->nullable();
            $table->unsignedInteger('quantity');
            $table->text('reason');
            $table->enum('status', ['requested', 'received', 'cancelled'])->default('requested');
            $table->foreignId('requested_by')->constrained('users');
            $table->dateTime('requested_at');
            $table->dateTime('closed_at')->nullable(); // received or cancelled
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('close_note')->nullable();
            $table->timestamps();
            $table->index(['ticket_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('parts_requisitions');
    }
};
