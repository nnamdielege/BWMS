<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the portal says about an order's delivery (PORTAL-INTEGRATION-SPEC,
 * optional fields): delivery_type is "standard", or "next_day" /
 * "next_day_cbd" / "next_day_north"; delivery_cutoff_at is when orders for
 * that delivery closed. Both null when the channel doesn't send them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_type', 32)->nullable()->after('delivery_date');
            $table->timestamp('delivery_cutoff_at')->nullable()->after('delivery_type');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['delivery_type', 'delivery_cutoff_at']);
        });
    }
};
