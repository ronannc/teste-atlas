<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Indicadores de reservas. SÓ a rotina de conciliação escreve aqui (recalculando a partir das datas
        // das reservas). Ficam separados de `events` e `users` para não concorrer com a edição dessas linhas.
        Schema::create('event_stats', function (Blueprint $table) {
            $table->foreignId('event_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('reservations_count')->default(0);
            $table->unsignedInteger('confirmed_count')->default(0);
            $table->unsignedInteger('cancelled_count')->default(0);
            $table->unsignedInteger('expired_count')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('customer_stats', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('reservations_count')->default(0);
            $table->unsignedInteger('confirmed_count')->default(0);
            $table->unsignedInteger('cancelled_count')->default(0);
            $table->unsignedInteger('expired_count')->default(0);
            $table->timestamp('updated_at')->nullable();
        });

        // Marca das execuções da conciliação: a última concluída define o ponto de partida da próxima.
        Schema::create('stats_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stats_reconciliations');
        Schema::dropIfExists('customer_stats');
        Schema::dropIfExists('event_stats');
    }
};
