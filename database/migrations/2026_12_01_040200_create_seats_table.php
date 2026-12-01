<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seats', function (Blueprint $table) {
            $table->id();
            // Desnormalizado de propósito: listar e travar assentos por evento sem junção.
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained()->cascadeOnDelete();
            $table->string('row_label', 4);
            $table->unsignedSmallInteger('number');

            // Sem coluna de estado: como o assento é reservado sem duplicidade é decidido na spec
            // `reserva-e-checkout`. Se a decisão exigir uma coluna, será uma migration nova.
            $table->unique(['sector_id', 'row_label', 'number']);
            $table->index(['event_id', 'sector_id', 'row_label', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seats');
    }
};
