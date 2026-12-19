<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

            $table->foreign('replaces_id')->references('id')->on('match_prices');
            $table->foreign('created_by_id')->references('id')->on('users');
            $table->foreign('deleted_by_id')->references('id')->on('users');
        });

        // Only one live price per start date. MySQL has no partial indexes, so
        // this functional index (MySQL 8.0.13+) indexes start_date for live rows
        // and NULL for expired ones; a unique index allows any number of NULLs.
        DB::statement('CREATE UNIQUE INDEX match_prices_live_start_date_unique
            ON match_prices ((IF(deleted_at IS NULL, start_date, NULL)))');
    }

    public function down(): void
    {
        Schema::dropIfExists('match_prices');
    }
};
