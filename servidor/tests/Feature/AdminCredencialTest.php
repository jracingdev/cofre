<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Servicos\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use OTPHP\TOTP;
use Tests\TestCase;

final class AdminCredencialTest extends TestCase
{
    use RefreshDatabase;

    private const SENHA = 'correta-cavalo-bateria';

    private const SEGREDO = 'JBSWY3DPEHPK3PXP';

    public function test_login_certo_abre_sessao_em_cookie_e_nao_revela_usuario_inexistente(): void
    {
        $this->ip('198.51.100.20');
        $this->credencial('dono');
        $codigo = TOTP::create(self::SEGREDO)->now();

        $entrada = $this->postJson('/v1/admin/entrar', [
            'usuario' => 'Dono',
            'senha' => self::SENHA,
            'codigo' => $codigo,
        ])->assertOk();
        $token = $entrada->json('token');
        $entrada->assertPlainCookie(Admin::COOKIE, $token);
        $this->assertStringNotContainsString(self::SENHA, json_encode($entrada->json(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::SENHA, DB::table('auditorias')->pluck('acao')->implode(' '));

        $csrf = $entrada->getCookie(Admin::COOKIE_CSRF, false)->getValue();
        $this->withCredentials()->withUnencryptedCookie(Admin::COOKIE, $token)
            ->getJson('/v1/admin/resumo')->assertOk()->assertJsonPath('cofres', 0);
        $this->withCredentials()->withUnencryptedCookie(Admin::COOKIE, $token)
            ->postJson('/v1/admin/sair')->assertStatus(419);
        $this->withCredentials()->withUnencryptedCookie(Admin::COOKIE, $token)
            ->withUnencryptedCookie(Admin::COOKIE_CSRF, $csrf)
            ->withHeader('X-Broquel-Admin-Csrf', $csrf)
            ->postJson('/v1/admin/sair')->assertOk();

        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'nao-existe',
            'senha' => 'outra-senha-longa',
            'codigo' => '000000',
        ])->assertStatus(401)->assertJsonPath('mensagem', 'Usuário ou senha incorretos.');
        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono',
            'senha' => 'outra-senha-longa',
            'codigo' => '000000',
        ])->assertStatus(401)->assertJsonPath('mensagem', 'Usuário ou senha incorretos.');
    }

    public function test_totp_errado_e_reusado_falham(): void
    {
        $this->ip('198.51.100.21');
        $this->credencial('dono');
        $codigo = TOTP::create(self::SEGREDO)->now();
        $errado = $codigo === '000000' ? '111111' : '000000';

        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono', 'senha' => self::SENHA, 'codigo' => $errado,
        ])->assertStatus(401)->assertJsonPath('mensagem', 'Código inválido.');
        $this->assertNull(DB::table('admins')->value('ultimo_passo'));

        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono', 'senha' => self::SENHA, 'codigo' => $codigo,
        ])->assertOk();
        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono', 'senha' => self::SENHA, 'codigo' => $codigo,
        ])->assertStatus(401)->assertJsonPath('erro', 'codigo_invalido');
        $this->assertSame(2, DB::table('auditorias')->where('resultado', 'totp')->count());
    }

    public function test_cinco_erros_bloqueiam_por_quinze_minutos(): void
    {
        $this->ip('198.51.100.22');
        $this->credencial('dono');
        $corpo = ['usuario' => 'dono', 'senha' => 'senha-errada-demais', 'codigo' => '000000'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/admin/entrar', $corpo)->assertStatus(401);
        }
        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono', 'senha' => self::SENHA, 'codigo' => TOTP::create(self::SEGREDO)->now(),
        ])->assertStatus(429)->assertJsonPath('erro', 'muitas_tentativas');

        $this->travel(16)->minutes();
        $this->postJson('/v1/admin/entrar', [
            'usuario' => 'dono', 'senha' => self::SENHA, 'codigo' => $this->codigo(),
        ])->assertOk();
    }

    public function test_comando_grava_e_recusa_codigo_errado(): void
    {
        $codigo = TOTP::create(self::SEGREDO)->now();
        $errado = $codigo === '000000' ? '111111' : '000000';
        $this->artisan('broquel:admin-credencial', [
            'usuario' => 'admin@jracing.dev.br',
            '--senha' => self::SENHA,
            '--segredo' => self::SEGREDO,
            '--codigo' => $errado,
        ])->assertFailed();
        $this->assertSame(0, DB::table('admins')->count());

        $this->artisan('broquel:admin-credencial', [
            'usuario' => 'admin@jracing.dev.br',
            '--senha' => self::SENHA,
            '--segredo' => self::SEGREDO,
            '--codigo' => $codigo,
        ])->assertSuccessful();
        $this->assertSame('admin@jracing.dev.br', DB::table('admins')->value('usuario'));
        $this->assertStringNotContainsString(self::SENHA, (string) DB::table('admins')->value('senha_hash'));
    }

    public function test_pagina_tem_formulario_acessivel(): void
    {
        $html = $this->get('/admin')->assertOk()->assertCookie(Admin::COOKIE_CSRF);
        $html->assertSee('autocomplete="username"', false);
        $html->assertSee('autocomplete="current-password"', false);
        $html->assertSee('autocomplete="one-time-code"', false);
        $html->assertSee('<label class="campo" for="usuario">', false);
        $html->assertSee('php artisan broquel:admin', false);
    }

    private function credencial(string $usuario): void
    {
        app(Admin::class)->definirCredencial($usuario, self::SENHA, self::SEGREDO, $this->codigo());
    }

    private function codigo(): string
    {
        return TOTP::create(self::SEGREDO)->at(now()->getTimestamp());
    }

    private function ip(string $ip): void
    {
        RateLimiter::clear('admin-entrada:ip:'.$ip);
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }
}
