<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // Preço em centavos de real (BRL). O mesmo para todos os assentos do setor.
            $table->unsignedInteger('price_cents');
            $table->unsignedSmallInteger('rows_count');
            $table->unsignedSmallInteger('seats_per_row');
            $table->timestamps();

            // Nome único por evento, garantido também no banco (criações concorrentes).
            $table->unique(['event_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sectors');
    }
};
