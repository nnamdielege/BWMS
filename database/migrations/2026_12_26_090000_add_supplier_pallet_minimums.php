<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier pallet minimums: pallet specs, their layer types, which products go on which layer
 * and in which carton, the supplier's minimum order in pallets, and the result kept on each PO.
 * Additive: with no minimum set, nothing behaves differently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pallet_specs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedSmallInteger('layers');
            $table->decimal('max_weight_kg', 8, 2)->nullable(); // for reference only, never checked
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['supplier_id', 'name']);
        });

        Schema::create('pallet_layer_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pallet_spec_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedSmallInteger('cartons_per_layer');
            $table->timestamps();
            $table->unique(['pallet_spec_id', 'name']);
        });

        Schema::create('pallet_product_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pallet_spec_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pallet_layer_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('carton_unit_id')->nullable()->constrained('product_units')->nullOnDelete(); // the pack that is one carton
            $table->timestamps();
            $table->unique(['pallet_spec_id', 'product_id']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedSmallInteger('min_order_pallets')->nullable()->after('moq_packs'); // null = no pallet minimum
            $table->foreignId('pallet_spec_id')->nullable()->after('min_order_pallets')->constrained()->nullOnDelete();
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            // PalletCalculator's result when it was approved (or sent), so later settings changes don't alter it.
            $table->json('pallet_check')->nullable()->after('override_reason');
            $table->string('pallet_override_reason', 500)->nullable()->after('pallet_check');
            $table->foreignId('pallet_override_by')->nullable()->after('pallet_override_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('pallet_override_at')->nullable()->after('pallet_override_by');
        });
    }

    /** Pallet settings and the overrides recorded on POs are lost; nothing else changes. */
    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pallet_override_by');
            $table->dropColumn(['pallet_check', 'pallet_override_reason', 'pallet_override_at']);
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pallet_spec_id');
            $table->dropColumn('min_order_pallets');
        });
        Schema::dropIfExists('pallet_product_assignments');
        Schema::dropIfExists('pallet_layer_types');
        Schema::dropIfExists('pallet_specs');
    }
};
