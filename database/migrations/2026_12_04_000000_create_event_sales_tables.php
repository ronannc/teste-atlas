<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Resumo de vendas por evento e dia (UTC). Como `event_stats`, SÓ a rotina de conciliação escreve aqui,
        // recalculando pelas datas das reservas: o relatório de vendas lê estas linhas e não agrega os milhares de
        // reservas e itens a cada requisição. Vendido = confirmado e não cancelado, no dia da confirmação; o
        // cancelado fica no dia do cancelamento.
        Schema::create('event_sales_daily', function (Blueprint $table) {
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('tickets_sold')->default(0);
            $table->unsignedInteger('reservations_confirmed')->default(0);
            $table->unsignedBigInteger('gross_cents')->default(0);
            $table->unsignedInteger('cancelled_reservations')->default(0);
            $table->unsignedInteger('cancelled_tickets')->default(0);
            $table->unsignedBigInteger('cancelled_cents')->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->primary(['event_id', 'date']);
        });

        // O mesmo, por setor (o cancelamento apaga os itens, então só existe vendido).
        Schema::create('event_sector_sales_daily', function (Blueprint $table) {
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->foreignId('sector_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('tickets_sold')->default(0);
            $table->unsignedBigInteger('gross_cents')->default(0);

            $table->primary(['event_id', 'date', 'sector_id']);
        });

        // A conciliação recalcula só os dias alterados: precisa achar as reservas de um evento por data.
        Schema::table('reservations', function (Blueprint $table) {
            $table->index(['event_id', 'confirmed_at']);
            $table->index(['event_id', 'cancelled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['event_id', 'confirmed_at']);
            $table->dropIndex(['event_id', 'cancelled_at']);
        });

        Schema::dropIfExists('event_sector_sales_daily');
        Schema::dropIfExists('event_sales_daily');
    }
};
