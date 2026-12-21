<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Servicos\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AsaasAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_planos_criam_editam_e_nao_apagam_os_que_estao_em_uso(): void
    {
        $token = $this->sessao();
        $this->withToken($token)->postJson('/v1/admin/planos', [
            'id' => 'familia',
            'nome' => 'Família',
            'preco_mensal' => '19,90',
            'preco_anual' => '199.00',
            'max_itens' => 100,
            'max_bytes' => 1000000,
            'max_aparelhos' => 3,
            'publico' => true,
        ])->assertCreated()->assertJsonPath('preco_centavos', 1990)->assertJsonPath('ativo', true);

        $this->withToken($token)->putJson('/v1/admin/planos/familia', [
            'nome' => 'Família plus',
            'preco_mensal' => '29,90',
            'preco_anual' => '',
            'publico' => false,
            'ativo' => true,
        ])->assertOk()->assertJsonPath('nome', 'Família plus')->assertJsonPath('preco_anual_centavos', null);

        $cofre = str_repeat('ab', 16);
        DB::table('cofres')->insert([
            'id' => $cofre, 'cabecalho_b64' => 'x', 'chave_publica' => str_repeat('0', 64),
            'restringir_ip' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cofre_planos')->insert([
            'cofre_id' => $cofre, 'plano_id' => 'familia', 'bloqueado' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->withToken($token)->deleteJson('/v1/admin/planos/familia')->assertStatus(409)->assertJsonPath('erro', 'plano_em_uso');
        $this->withToken($token)->postJson('/v1/admin/planos/familia/desativar')->assertOk();
        $this->assertFalse((bool) DB::table('planos')->where('id', 'familia')->value('ativo'));
        $this->assertSame('familia', DB::table('cofre_planos')->where('cofre_id', $cofre)->value('plano_id'));
        $this->withToken($token)->deleteJson('/v1/admin/planos/completo')->assertStatus(409);
        $this->assertNotNull(DB::table('planos')->where('id', 'ilimitado')->value('id'));
        $this->assertSame('admin.plano', DB::table('auditorias')->where('resultado', 'criado')->value('acao'));
    }

    public function test_sem_chave_o_painel_avisa_e_nao_chama_o_asaas(): void
    {
        config(['broquel.asaas_api_key' => '']);
        Http::fake();
        $token = $this->sessao();
        $this->withToken($token)->getJson('/v1/admin/cobrancas')->assertOk()->assertJsonPath('asaas', false);
        $this->withToken($token)->postJson('/v1/admin/cobrancas', [])->assertStatus(503)->assertJsonPath('erro', 'asaas_desligado');
        Http::assertNothingSent();
    }

    public function test_cria_cancela_e_reenvia_sem_dados_de_cartao(): void
    {
        config(['broquel.asaas_api_key' => 'chave-de-teste', 'broquel.asaas_ambiente' => 'sandbox']);
        $conta = $this->conta();
        DB::table('planos')->where('id', 'completo')->update(['preco_centavos' => 1990, 'preco_anual_centavos' => 19900]);
        Http::fake(function ($pedido) {
            $this->assertArrayNotHasKey('creditCard', $pedido->data());
            $url = $pedido->url();
            if (str_ends_with($url, '/customers')) {
                return Http::response(['id' => 'cus_1'], 200);
            }
            if (str_ends_with($url, '/subscriptions')) {
                $this->assertSame('UNDEFINED', $pedido->data()['billingType']);

                return Http::response(['id' => 'sub_1'], 200);
            }
            if (str_contains($url, '/payments')) {
                return Http::response(['data' => [[
                    'id' => 'pay_1', 'status' => 'PENDING', 'value' => 19.9,
                    'dueDate' => now()->addDay()->toDateString(),
                    'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_1',
                ]]], 200);
            }
            if ($pedido->method() === 'DELETE') {
                return Http::response(['deleted' => true], 200);
            }

            return Http::response(['erro' => 'inesperado'], 500);
        });
        $token = $this->sessao();
        $criada = $this->withToken($token)->postJson('/v1/admin/cobrancas', [
            'conta_id' => $conta,
            'plano_id' => 'completo',
            'ciclo' => 'mensal',
            'vencimento' => now()->addDay()->toDateString(),
            'cpf' => '529.982.247-25',
        ])->assertCreated();
        $this->assertSame('https://sandbox.asaas.com/i/pay_1', $criada->json('link'));
        $this->assertSame('cus_1', DB::table('assinaturas')->value('asaas_cliente_id'));
        $id = $criada->json('id');
        $this->withToken($token)->postJson('/v1/admin/cobrancas/'.$id.'/link')->assertOk()->assertJsonPath('link', 'https://sandbox.asaas.com/i/pay_1');
        $this->withToken($token)->postJson('/v1/admin/cobrancas/'.$id.'/cancelar')->assertOk();
        $this->assertSame('cancelada', DB::table('assinaturas')->where('id', $id)->value('status'));
        $painel = $this->withToken($token)->getJson('/v1/admin/cobrancas')->assertOk()->json('contas.0');
        $this->assertSame('em_dia', $painel['status']);
        $this->assertArrayNotHasKey('cabecalho_b64', $painel);
    }

    public function test_webhook_do_asaas_traduz_confirma_e_nao_repete(): void
    {
        config(['broquel.asaas_webhook_token' => '']);
        $this->postJson('/v1/cobranca/asaas', [])->assertStatus(404);
        config(['broquel.asaas_webhook_token' => 'token-de-webhook-com-32-caracteres-ok']);
        $this->postJson('/v1/cobranca/asaas', ['id' => 'evt_1', 'event' => 'PAYMENT_RECEIVED'])->assertStatus(401);

        $conta = $this->conta();
        $cofre = str_repeat('cd', 16);
        DB::table('cofres')->insert([
            'id' => $cofre, 'cabecalho_b64' => 'x', 'chave_publica' => str_repeat('0', 64),
            'restringir_ip' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('conta_cofres')->insert(['conta_id' => $conta, 'cofre_id' => $cofre, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('itens')->insert([
            'cofre_id' => $cofre, 'item_id' => str_repeat('11', 16), 'revisao' => 1,
            'criado_em_ms' => 1, 'atualizado_em_ms' => 1, 'apagado' => false, 'blob_b64' => 'cifrado',
            'cursor' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $assinatura = (string) Str::uuid();
        DB::table('assinaturas')->insert([
            'id' => $assinatura, 'conta_id' => $conta, 'plano_id' => 'completo', 'ciclo' => 'mensal',
            'asaas_cliente_id' => 'cus_1', 'asaas_assinatura_id' => 'sub_1', 'status' => 'ativa',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $corpo = [
            'id' => 'evt_pago',
            'event' => 'PAYMENT_RECEIVED',
            'payment' => [
                'id' => 'pay_9', 'subscription' => 'sub_1', 'externalReference' => $conta,
                'value' => 19.9, 'dueDate' => '2026-12-01', 'status' => 'RECEIVED',
                'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_9',
            ],
        ];
        $cabecalho = ['asaas-access-token' => 'token-de-webhook-com-32-caracteres-ok'];
        $this->postJson('/v1/cobranca/asaas', $corpo, $cabecalho)->assertOk()->assertJsonPath('resultado', 'aplicado');
        $this->postJson('/v1/cobranca/asaas', $corpo, $cabecalho)->assertOk()->assertJsonPath('resultado', 'repetido');
        $this->assertSame('completo', DB::table('cofre_planos')->where('cofre_id', $cofre)->value('plano_id'));
        $this->assertNotNull(DB::table('cofre_planos')->where('cofre_id', $cofre)->value('valido_ate'));
        $this->assertSame(1, DB::table('itens')->count());

        $atraso = [
            'id' => 'evt_atraso',
            'event' => 'PAYMENT_OVERDUE',
            'payment' => ['id' => 'pay_8', 'subscription' => 'sub_1', 'externalReference' => $conta, 'value' => 19.9, 'dueDate' => '2026-11-01', 'status' => 'OVERDUE'],
        ];
        $this->postJson('/v1/cobranca/asaas', $atraso, $cabecalho)->assertOk()->assertJsonPath('resultado', 'aplicado');
        $this->assertSame(1, DB::table('itens')->count());
        $this->assertSame('vencido', DB::table('pagamentos')->where('asaas_pagamento_id', 'pay_8')->value('status'));
    }

    public function test_webhook_nao_encurta_plano_nem_aceita_link_ou_assinatura_estranha(): void
    {
        config(['broquel.asaas_webhook_token' => 'token-de-webhook-com-32-caracteres-ok']);
        $cabecalho = ['asaas-access-token' => 'token-de-webhook-com-32-caracteres-ok'];
        $conta = $this->conta();
        $cofre = str_repeat('ef', 16);
        DB::table('cofres')->insert([
            'id' => $cofre, 'cabecalho_b64' => 'x', 'chave_publica' => str_repeat('0', 64),
            'restringir_ip' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('conta_cofres')->insert(['conta_id' => $conta, 'cofre_id' => $cofre, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assinaturas')->insert([
            'id' => (string) Str::uuid(), 'conta_id' => $conta, 'plano_id' => 'completo', 'ciclo' => 'mensal',
            'asaas_cliente_id' => 'cus_2', 'asaas_assinatura_id' => 'sub_2', 'status' => 'ativa',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $evento = fn (string $id, string $pagamento, string $vencimento, string $assinatura = 'sub_2', string $link = 'https://www.asaas.com/i/x', string $nome = 'PAYMENT_RECEIVED') => [
            'id' => $id, 'event' => $nome,
            'payment' => [
                'id' => $pagamento, 'subscription' => $assinatura, 'externalReference' => $conta,
                'value' => 19.9, 'dueDate' => $vencimento, 'invoiceUrl' => $link,
            ],
        ];

        // Dinheiro em mãos conta como pago.
        $this->postJson('/v1/cobranca/asaas', $evento('e1', 'p_novo', '2027-03-01', nome: 'PAYMENT_RECEIVED_IN_CASH'), $cabecalho)
            ->assertOk()->assertJsonPath('resultado', 'aplicado');
        $validade = DB::table('cofre_planos')->where('cofre_id', $cofre)->value('valido_ate');
        $this->assertStringStartsWith('2027-04-01', (string) $validade);

        // Cobrança antiga paga depois não puxa a validade para trás.
        $this->postJson('/v1/cobranca/asaas', $evento('e2', 'p_velho', '2027-01-01'), $cabecalho)
            ->assertOk()->assertJsonPath('resultado', 'aplicado');
        $this->assertSame($validade, DB::table('cofre_planos')->where('cofre_id', $cofre)->value('valido_ate'));

        // Assinatura que o Broquel não criou não estende o plano.
        $this->postJson('/v1/cobranca/asaas', $evento('e3', 'p_outra', '2028-01-01', 'sub_desconhecida'), $cabecalho)
            ->assertOk()->assertJsonPath('resultado', 'ignorado');
        $this->assertSame($validade, DB::table('cofre_planos')->where('cofre_id', $cofre)->value('valido_ate'));

        // Link que não é https do Asaas não chega ao painel.
        $this->postJson('/v1/cobranca/asaas', $evento('e4', 'p_link', '2027-05-01', link: 'javascript:alert(1)', nome: 'PAYMENT_CREATED'), $cabecalho)
            ->assertOk();
        $this->assertNull(DB::table('pagamentos')->where('asaas_pagamento_id', 'p_link')->value('link'));
        $this->assertNull(\App\Servicos\Assinaturas::linkSeguro('https://asaas.com.evil.example/i/1'));
        $this->assertNull(\App\Servicos\Assinaturas::linkSeguro('http://www.asaas.com/i/1'));
        $this->assertSame('https://sandbox.asaas.com/i/1', \App\Servicos\Assinaturas::linkSeguro('https://sandbox.asaas.com/i/1'));
    }

    private function sessao(): string
    {
        $link = app(Admin::class)->novoLink();

        return $this->postJson('/v1/admin/entrar', ['token' => substr($link, strpos($link, '#t=') + 3)])->json('token');
    }

    private function conta(): string
    {
        $id = (string) Str::uuid();
        DB::table('contas')->insert(['id' => $id, 'email' => $id.'@exemplo.com', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
