<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two ways to price a jewellery piece.
 *
 * calculated: gold rate x weight + making + stones, worked out at sale time
 *             (how every piece behaved before this change, so it is the default).
 * fixed:      the selling price is typed on the piece and used as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jewellery_items', function (Blueprint $table): void {
            $table->string('pricing_mode', 20)->default('calculated')->after('net_weight');
            $table->decimal('fixed_price', 12, 2)->nullable()->after('pricing_mode');
        });
    }

    public function down(): void
    {
        Schema::table('jewellery_items', function (Blueprint $table): void {
            $table->dropColumn(['pricing_mode', 'fixed_price']);
        });
    }
};
