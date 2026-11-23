<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Preço anual e desativação dos planos, mais a assinatura Asaas. Nada de conteúdo de cofre. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planos', function (Blueprint $table) {
            $table->unsignedInteger('preco_anual_centavos')->nullable()->after('preco_centavos');
            $table->boolean('ativo')->default(true)->after('publico');
        });

        Schema::create('assinaturas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('conta_id')->index();
            $table->string('plano_id', 32);
            $table->string('ciclo', 8);
            $table->string('asaas_cliente_id', 40)->nullable();
            $table->string('asaas_assinatura_id', 40)->nullable()->index();
            $table->string('status', 16);
            $table->timestamp('proximo_vencimento')->nullable();
            $table->string('link_pagamento', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('pagamentos', function (Blueprint $table) {
            $table->id();
            $table->uuid('assinatura_id')->nullable()->index();
            $table->uuid('conta_id')->index();
            $table->string('asaas_pagamento_id', 40)->nullable()->unique();
            $table->unsignedInteger('valor_centavos')->default(0);
            $table->string('status', 16);
            $table->date('vencimento')->nullable();
            $table->timestamp('pago_em')->nullable();
            $table->string('link', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagamentos');
        Schema::dropIfExists('assinaturas');
        Schema::table('planos', function (Blueprint $table) {
            $table->dropColumn(['preco_anual_centavos', 'ativo']);
        });
    }
};
