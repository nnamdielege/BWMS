<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order line reduced or removed after it was picked holds its order back at dispatch
 * until a person returns the excess to its bin or confirms sending what was picked.
 * One row per decision: who, when, which, and the figures it was made on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pick_excess_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pick_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_line_id')->constrained()->cascadeOnDelete();
            $table->string('choice', 16);                       // returned | sent
            $table->unsignedInteger('picked_base');             // picked when it was decided
            $table->unsignedInteger('needed_base');             // what the order still needed then
            $table->json('bins')->nullable();                   // returned: [{bin, lot, qty_base}]
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['pick_list_id', 'order_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pick_excess_decisions');
    }
};
