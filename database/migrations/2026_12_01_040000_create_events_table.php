<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            // O organizador é removido por soft delete, então a chave nunca fica órfã.
            $table->foreignId('organizer_id')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('venue');
            // Sempre em UTC.
            $table->dateTime('starts_at');
            $table->dateTime('sales_open_at');
            $table->timestamps();

            // Listagem do organizador e catálogo ordenado por data.
            $table->index(['organizer_id', 'starts_at']);
            $table->index('starts_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
