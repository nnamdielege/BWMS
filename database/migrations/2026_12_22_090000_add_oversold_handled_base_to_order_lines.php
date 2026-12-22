<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Mark flags handled" remembers how short each line was when it was handled, so the
 * line is flagged again only if the shortage grows beyond that. Reset once stock covers it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->unsignedInteger('oversold_handled_base')->default(0)->after('oversold_base');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->dropColumn('oversold_handled_base');
        });
    }
};
