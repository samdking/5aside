<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('player_id');
            $table->integer('amount'); // pence; negative for refunds/corrections
            $table->date('date');
            $table->timestamps();

            $table->foreign('player_id')->references('id')->on('players');
            $table->index(['player_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
