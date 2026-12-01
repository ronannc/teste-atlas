<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // CPF criptografado (cast "encrypted"): o valor em claro nunca é gravado.
            $table->text('cpf')->nullable()->after('email');
            // Hash do CPF normalizado: permite unicidade e busca sem expor o valor.
            $table->char('cpf_hash', 64)->nullable()->unique()->after('cpf');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['cpf_hash']);
            $table->dropColumn(['cpf', 'cpf_hash']);
        });
    }
};
