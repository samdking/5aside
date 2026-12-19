<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Match prices and payments are append-only.
 *
 * Amending a match price expires (soft-deletes) the live row and inserts a
 * replacement pointing back at it via replaces_id, so the full history is
 * kept. Payments are never changed: mistakes are corrected with a further
 * (negative) payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_prices', function (Blueprint $table) {
            $table->dropUnique(['start_date']);
            $table->index('start_date');

            // Nullable: only amendments replace a row, and rows created
            // outside the API (scripts, migrations) have no user.
            $table->unsignedInteger('replaces_id')->nullable()->unique()->after('start_date');
            $table->unsignedInteger('created_by_id')->nullable()->after('replaces_id');
            $table->dropColumn('updated_at');
            $table->softDeletes();
            $table->unsignedInteger('deleted_by_id')->nullable();

            // Equal to start_date for live rows, NULL once expired, so only
            // one live price can exist per date (MySQL 5.7 has no partial indexes).
            $table->date('live_start_date')
                ->virtualAs('IF(deleted_at IS NULL, start_date, NULL)')
                ->unique();

            $table->foreign('replaces_id')->references('id')->on('match_prices');
            $table->foreign('created_by_id')->references('id')->on('users');
            $table->foreign('deleted_by_id')->references('id')->on('users');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedInteger('created_by_id')->nullable()->after('date');
            $table->dropColumn('updated_at');

            $table->foreign('created_by_id')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['created_by_id']);
            $table->dropColumn('created_by_id');
            $table->timestamp('updated_at')->nullable();
        });

        Schema::table('match_prices', function (Blueprint $table) {
            $table->dropForeign(['replaces_id']);
            $table->dropForeign(['created_by_id']);
            $table->dropForeign(['deleted_by_id']);
            $table->dropUnique(['live_start_date']);
            $table->dropColumn('live_start_date');
        });

        // Expired history can't fit the old one-row-per-date schema.
        \DB::table('match_prices')->whereNotNull('deleted_at')->delete();

        Schema::table('match_prices', function (Blueprint $table) {
            $table->dropUnique(['replaces_id']);
            $table->dropColumn(['replaces_id', 'created_by_id', 'deleted_at', 'deleted_by_id']);
            $table->timestamp('updated_at')->nullable();
            $table->dropIndex(['start_date']);
            $table->unique('start_date');
        });
    }
};
