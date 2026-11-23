<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Servicos\Admin;
use App\Servicos\Fatores;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use OTPHP\TOTP;
use Paragonie\ConstantTime\Base32;
use Tests\TestCase;

final class TotpSegredoTest extends TestCase
{
    use RefreshDatabase;

    public function test_segredo_novo_tem_160_bits_e_o_codigo_bate_com_a_rfc6238(): void
    {
        // Vetor do apêndice B da RFC 6238, SHA1, tempo 59. Não usa o otphp.
        $this->assertSame('287082', $this->codigoRfc('12345678901234567890', 59));

        $admin = app(Admin::class);
        $segredo = $admin->gerarSegredoTotp();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $segredo);
        $this->assertSame(20, strlen(Base32::decodeUpper($segredo)));

        $uri = $admin->uriTotp('dono@exemplo.com', $segredo);
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('issuer=Broquel', $uri);
        $this->assertStringContainsString('algorithm=SHA1', $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
        $this->assertStringContainsString('secret='.$segredo, $uri);

        $codigo = $this->codigoRfc(Base32::decodeUpper($segredo), now()->getTimestamp());
        $admin->definirCredencial('dono', 'correta-cavalo-bateria', $segredo, $codigo);
        $this->assertSame('dono', DB::table('admins')->value('usuario'));
    }

    public function test_segredo_antigo_longo_continua_valendo(): void
    {
        $longo = TOTP::generate()->getSecret();
        $this->assertGreaterThan(32, strlen($longo));
        $id = str_repeat('ab', 16);
        DB::table('cofres')->insert([
            'id' => $id,
            'cabecalho_b64' => 'x',
            'chave_publica' => str_repeat('0', 64),
            'restringir_ip' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('totps')->insert([
            'cofre_id' => $id,
            'segredo_cifrado' => encrypt($longo),
            'confirmado_em' => now(),
            'ultimo_passo' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $codigo = $this->codigoRfc(Base32::decodeUpper($longo), now()->getTimestamp());
        $this->assertTrue(app(Fatores::class)->totpConfere($id, $codigo));
    }

    /** HMAC-SHA1 e truncamento da RFC 4226/6238, sem a biblioteca de TOTP. */
    private function codigoRfc(string $segredoBinario, int $tempo): string
    {
        $contador = intdiv($tempo, 30);
        $mensagem = pack('J', $contador);
        $hash = hash_hmac('sha1', $mensagem, $segredoBinario, true);
        $offset = ord($hash[19]) & 0x0F;
        $binario = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binario % 1_000_000), 6, '0', STR_PAD_LEFT);
    }
}
