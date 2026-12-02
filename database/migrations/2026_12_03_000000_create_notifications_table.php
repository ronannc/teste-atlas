<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Outbox das notificações ao comprador: nasce na mesma transação que emite os ingressos, então uma compra
        // confirmada nunca fica sem notificação por causa de uma falha na fila. O envio é feito por um job.
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            // Vai no cabeçalho `Idempotency-Key` da chamada ao provedor (correlação nos logs dele).
            $table->char('uuid', 36)->unique();
            $table->foreignId('reservation_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('type', 30);
            $table->string('status', 10)->default('pending');
            // Só conta chamadas feitas ao provedor (esperar o circuito aberto não gasta tentativa).
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            // Último despacho do job (confirmação, nova tentativa, varredura ou reenvio). A varredura só redespacha
            // o que continua pendente depois de um tempo, para uma fila atrasada não ser inundada de duplicatas.
            $table->dateTime('dispatched_at')->nullable();
            // Reivindicação do job: dois jobs da mesma notificação nunca chamam o provedor ao mesmo tempo.
            $table->dateTime('locked_until')->nullable();
            // Último erro do provedor, guardado como HISTÓRICO (não é apagado no sucesso) para o Grafana mostrar uma
            // queda que já passou. Uma falha que abre ou mantém aberto o circuito vem com o prefixo `circuito aberto`.
            $table->string('last_error', 255)->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->timestamps();

            // Idempotência: no máximo uma notificação por compra e tipo.
            $table->unique(['reservation_id', 'type']);
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
