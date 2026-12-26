<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a reorder suggestion added to a PO to reach the supplier's pallet minimum, or why it couldn't,
 * and per line what was suggested and what was added. Null on every PO made any other way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->json('pallet_top_up')->nullable()->after('pallet_override_at'));
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->json('suggestion')->nullable()->after('notes'));
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', fn (Blueprint $table) => $table->dropColumn('suggestion'));
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn('pallet_top_up'));
    }
};
