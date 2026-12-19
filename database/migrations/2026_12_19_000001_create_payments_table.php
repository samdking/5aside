<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments are never changed: a mistake is corrected with a further
 * (negative) payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('player_id');
            $table->integer('amount'); // pence; negative for refunds/corrections
            $table->date('date');
            $table->unsignedInteger('created_by_id')->nullable(); // null if created outside the API
            $table->timestamp('created_at')->nullable();

            $table->foreign('player_id')->references('id')->on('players');
            $table->foreign('created_by_id')->references('id')->on('users');
            $table->index(['player_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
