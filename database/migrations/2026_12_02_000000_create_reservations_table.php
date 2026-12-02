<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cabeçalho da compra. Nunca é apagado: serve de base para contagens e relatórios.
        // O estado (pendente, confirmada, cancelada, expirada) é deduzido das datas, sem coluna `status`.
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('event_id')->constrained();
            $table->unsignedSmallInteger('seat_count');
            $table->unsignedBigInteger('total_cents');
            $table->dateTime('expires_at');
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            // Expirada = sem `confirmed_at` e com `expires_at` no passado. Não existe coluna para isso.
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['event_id', 'created_at']);
            $table->index('expires_at');
            $table->index('updated_at');
        });

        // Um item por assento seguro ou vendido. O UNIQUE em `seat_id` é a garantia final, no banco, de que
        // um assento nunca fica em duas reservas ao mesmo tempo. Itens de reserva abandonada são apagados.
        Schema::create('reservation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seat_id')->unique()->constrained();
            $table->unsignedInteger('price_cents');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_items');
        Schema::dropIfExists('reservations');
    }
};
