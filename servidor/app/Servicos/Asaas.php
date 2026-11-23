<?php

declare(strict_types=1);

namespace App\Servicos;

use App\Excecoes\PedidoInvalido;
use Illuminate\Support\Facades\Http;

/** Cliente da API v3 do Asaas. Nunca envia dados de cartão. A chave sai só do ambiente. */
final class Asaas
{
    public function configurado(): bool
    {
        return $this->chave() !== '';
    }

    public function ambiente(): string
    {
        return (string) config('broquel.asaas_ambiente');
    }

    /** @param array<string, mixed>|null $corpo @return array<string, mixed> */
    public function enviar(string $metodo, string $caminho, ?array $corpo = null): array
    {
        if (! $this->configurado()) {
            throw new PedidoInvalido('asaas_desligado', 'O Asaas não está configurado.', 503);
        }
        $pedido = Http::withHeaders([
            'access_token' => $this->chave(),
            'User-Agent' => 'Broquel',
            'Accept' => 'application/json',
        ])->asJson()->timeout(20);
        $url = $this->base().$caminho;
        $resposta = $corpo === null
            ? $pedido->send($metodo, $url)
            : $pedido->send($metodo, $url, ['json' => $corpo]);
        if ($resposta->failed()) {
            $erros = $resposta->json('errors');
            $descricao = is_array($erros) && isset($erros[0]['description']) ? (string) $erros[0]['description'] : '';
            throw new PedidoInvalido('asaas', $descricao !== '' ? $descricao : 'O Asaas recusou o pedido.', 502);
        }
        $json = $resposta->json();

        return is_array($json) ? $json : [];
    }

    private function chave(): string
    {
        return (string) config('broquel.asaas_api_key');
    }

    private function base(): string
    {
        return $this->ambiente() === 'producao'
            ? 'https://api.asaas.com/v3'
            : 'https://api-sandbox.asaas.com/v3';
    }
}
