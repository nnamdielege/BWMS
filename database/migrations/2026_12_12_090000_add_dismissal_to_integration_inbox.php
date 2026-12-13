<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dismissing a parked inbound order (status "dismissed"): who, when, why, and the
 * channel version it was dismissed at. A later event for the order is only processed
 * once the channel's version is newer than dismissed_version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_inbox', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable()->after('processed_at');
            $table->foreignId('dismissed_by')->nullable()->after('dismissed_at')->constrained('users')->nullOnDelete();
            $table->string('dismiss_reason', 255)->nullable()->after('dismissed_by');
            // Ordermentum updatedAt in ms (the same scale as orders.external_version); null = unknown.
            $table->unsignedBigInteger('dismissed_version')->nullable()->after('dismiss_reason');
        });
    }

    public function down(): void
    {
        Schema::table('integration_inbox', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dismissed_by');
            $table->dropColumn(['dismissed_at', 'dismiss_reason', 'dismissed_version']);
        });
    }
};
