<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_prices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('price'); // pence per match
            $table->date('start_date')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_prices');
    }
};
