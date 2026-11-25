<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual (off-stock) lines on quotations and delivery notes.
 *
 * A manual line is typed in and points at no stock record until the document
 * is invoiced. is_manual marks it; null stock ids alone do not, because old
 * rows carry them too. manual_details keeps what was typed, so the line can
 * be edited again and turned into a real stock record later.
 */
return new class extends Migration
{
    private const TABLES = ['quotation_items', 'delivery_note_items'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->boolean('is_manual')->default(false)->after('stone_id');
                $table->json('manual_details')->nullable()->after('is_manual');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['is_manual', 'manual_details']);
            });
        }
    }
};
