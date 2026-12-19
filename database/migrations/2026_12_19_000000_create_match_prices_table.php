<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Match prices are append-only. Amending a price expires (soft-deletes) the
 * live row and inserts a replacement pointing back at it via replaces_id, so
 * the full history is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_prices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('price'); // pence per match
            $table->date('start_date')->index();

            // Nullable: only amendments replace a row, and rows created
            // outside the API (scripts, migrations) have no user.
            $table->unsignedInteger('replaces_id')->nullable()->unique();
            $table->unsignedInteger('created_by_id')->nullable();
            $table->timestamp('created_at')->nullable();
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
    }

    public function down(): void
    {
        Schema::dropIfExists('match_prices');
    }
};
