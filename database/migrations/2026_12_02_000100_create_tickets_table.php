<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained();
            $table->foreignId('seat_id')->constrained();
            // Aponta para o cadastro mesmo depois de anonimizado (soft delete): o ingresso não depende dele.
            $table->foreignId('user_id')->constrained();
            // Preço do assento no momento da emissão (copiado: o ingresso não depende do item da reserva).
            $table->unsignedInteger('price_cents');
            // Código aleatório e único: é tudo o que o QR contém.
            $table->char('code', 32)->unique();
            // Cópia própria do CPF do comprador (LGPD: criptografado + hash), para conferência na entrada.
            $table->text('cpf')->nullable();
            $table->char('cpf_hash', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            // Impede dois ingressos para o mesmo assento na mesma compra.
            $table->unique(['reservation_id', 'seat_id']);
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
