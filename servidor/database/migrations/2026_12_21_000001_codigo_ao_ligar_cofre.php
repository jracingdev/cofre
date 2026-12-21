<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ligar o cofre à conta pede um código que só aparece dentro do cofre aberto.
// Quem recebe o e-mail por engano tem o link, mas não o código.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conta_links', function (Blueprint $table) {
            $table->char('codigo_hash', 64)->nullable();
            $table->unsignedSmallInteger('tentativas')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('conta_links', function (Blueprint $table) {
            $table->dropColumn(['codigo_hash', 'tentativas']);
        });
    }
};
