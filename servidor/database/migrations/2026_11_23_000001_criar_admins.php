<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Credencial do painel /admin. A senha fica em Argon2id. O segredo TOTP fica cifrado com a APP_KEY. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('usuario', 64)->unique();
            $table->string('senha_hash', 255);
            $table->text('totp_segredo');
            $table->unsignedInteger('ultimo_passo')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admins');
    }
};
