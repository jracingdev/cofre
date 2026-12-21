<?php

declare(strict_types=1);

namespace App\Servicos;

use App\Excecoes\PedidoInvalido;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Assinatura no Asaas e leitura para o painel.
 * O Broquel não vê cartão: o cliente paga no link do Asaas (PIX, boleto ou cartão).
 */
final class Assinaturas
{
    /** Eventos do Asaas que confirmam o pagamento. Dinheiro em mãos também conta. */
    private const PAGO = ['PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED', 'PAYMENT_RECEIVED_IN_CASH'];

    public function __construct(
        private readonly Asaas $asaas,
        private readonly Cobranca $cobranca,
        private readonly Planos $planos,
    ) {}

    /** @return array{asaas: bool, ambiente: string, contas: list<array<string, mixed>>} */
    public function painel(): array
    {
        $contas = DB::table('contas')->orderBy('email')->get();
        $cofres = DB::table('conta_cofres')->get()->groupBy('conta_id');
        $assinaturas = DB::table('assinaturas')->orderByDesc('created_at')->get()->groupBy('conta_id');
        $pagamentos = DB::table('pagamentos')->orderByDesc('vencimento')->get()->groupBy('conta_id');

        return [
            'asaas' => $this->asaas->configurado(),
            'ambiente' => $this->asaas->ambiente(),
            'contas' => $contas->map(function ($conta) use ($cofres, $assinaturas, $pagamentos) {
                $listaCofres = ($cofres[$conta->id] ?? collect())->map(function ($ligacao) {
                    $situacao = $this->planos->situacao($ligacao->cofre_id);

                    return [
                        'cofre_id' => $ligacao->cofre_id,
                        'plano' => $situacao['plano']['nome'],
                        'plano_id' => $situacao['plano']['id'],
                        'valido_ate' => $situacao['valido_ate'],
                        'somente_leitura' => $situacao['somente_leitura'],
                    ];
                })->values()->all();
                $assinatura = ($assinaturas[$conta->id] ?? collect())->first();
                $historico = ($pagamentos[$conta->id] ?? collect())->take(20)->map(fn ($p) => [
                    'valor_centavos' => (int) $p->valor_centavos,
                    'status' => (string) $p->status,
                    'vencimento' => $p->vencimento,
                    'pago_em' => $p->pago_em === null ? null : Carbon::parse($p->pago_em)->toIso8601String(),
                    'link' => $p->link,
                ])->all();

                return [
                    'conta_id' => $conta->id,
                    'email' => $conta->email,
                    'status' => $this->status($listaCofres, $historico, $assinatura),
                    'cofres' => $listaCofres,
                    'assinatura' => $assinatura === null ? null : [
                        'id' => $assinatura->id,
                        'plano_id' => $assinatura->plano_id,
                        'ciclo' => $assinatura->ciclo,
                        'status' => $assinatura->status,
                        'proximo_vencimento' => $assinatura->proximo_vencimento === null ? null : Carbon::parse($assinatura->proximo_vencimento)->toIso8601String(),
                        'link' => $assinatura->link_pagamento,
                    ],
                    'pagamentos' => $historico,
                ];
            })->all(),
        ];
    }

    /** @param array<string, mixed> $dados @return array<string, mixed> */
    public function criar(array $dados): array
    {
        if (! $this->asaas->configurado()) {
            throw new PedidoInvalido('asaas_desligado', 'O Asaas não está configurado.', 503);
        }
        $conta = DB::table('contas')->where('id', (string) ($dados['conta_id'] ?? ''))->first();
        if ($conta === null) {
            throw new PedidoInvalido('nao_encontrado', 'Conta não encontrada.', 404);
        }
        $plano = $this->planos->plano((string) ($dados['plano_id'] ?? ''));
        $linha = DB::table('planos')->where('id', $plano['id'])->first();
        if ($linha === null || ! (bool) ($linha->ativo ?? true)) {
            throw new PedidoInvalido('plano_invalido', 'Esse plano está desativado.');
        }
        $ciclo = (string) ($dados['ciclo'] ?? '');
        if (! in_array($ciclo, ['mensal', 'anual'], true)) {
            throw new PedidoInvalido('formato_invalido', 'Escolha o ciclo mensal ou anual.');
        }
        $centavos = $ciclo === 'anual' ? $linha->preco_anual_centavos : $linha->preco_centavos;
        if ($centavos === null || (int) $centavos <= 0) {
            throw new PedidoInvalido('formato_invalido', 'Esse plano não tem preço nesse ciclo.');
        }
        if (DB::table('assinaturas')->where('conta_id', $conta->id)->where('status', 'ativa')->exists()) {
            throw new PedidoInvalido('assinatura_ativa', 'Essa conta já tem uma assinatura ativa. Cancele antes de criar outra.', 409);
        }
        try {
            $vencimento = Carbon::parse((string) ($dados['vencimento'] ?? ''))->startOfDay();
        } catch (\Throwable) {
            throw new PedidoInvalido('formato_invalido', 'Data do primeiro vencimento inválida.');
        }
        if ($vencimento->copy()->endOfDay()->isPast()) {
            throw new PedidoInvalido('formato_invalido', 'O primeiro vencimento não pode ser no passado.');
        }
        $cpf = preg_replace('/\D/', '', (string) ($dados['cpf'] ?? '')) ?? '';
        if ($cpf !== '' && ! in_array(strlen($cpf), [11, 14], true)) {
            throw new PedidoInvalido('formato_invalido', 'CPF ou CNPJ inválido.');
        }

        $clienteId = DB::table('assinaturas')->where('conta_id', $conta->id)->whereNotNull('asaas_cliente_id')->value('asaas_cliente_id');
        if (! is_string($clienteId) || $clienteId === '') {
            $corpoCliente = [
                'name' => (string) $conta->email,
                'email' => (string) $conta->email,
                'externalReference' => (string) $conta->id,
                'notificationDisabled' => false,
            ];
            if ($cpf !== '') {
                $corpoCliente['cpfCnpj'] = $cpf;
            }
            $cliente = $this->asaas->enviar('POST', '/customers', $corpoCliente);
            $clienteId = (string) ($cliente['id'] ?? '');
            if ($clienteId === '') {
                throw new PedidoInvalido('asaas', 'O Asaas não devolveu o cliente.', 502);
            }
        }
        $criada = $this->asaas->enviar('POST', '/subscriptions', [
            'customer' => $clienteId,
            'billingType' => 'UNDEFINED',
            'value' => round(((int) $centavos) / 100, 2),
            'nextDueDate' => $vencimento->toDateString(),
            'cycle' => $ciclo === 'anual' ? 'YEARLY' : 'MONTHLY',
            'description' => 'Broquel '.$plano['nome'],
            'externalReference' => (string) $conta->id,
        ]);
        $assinaturaId = (string) ($criada['id'] ?? '');
        if ($assinaturaId === '') {
            throw new PedidoInvalido('asaas', 'O Asaas não devolveu a assinatura.', 502);
        }
        $link = $this->linkAberto($assinaturaId);
        $id = (string) Str::uuid();
        DB::table('assinaturas')->insert([
            'id' => $id,
            'conta_id' => $conta->id,
            'plano_id' => $plano['id'],
            'ciclo' => $ciclo,
            'asaas_cliente_id' => $clienteId,
            'asaas_assinatura_id' => $assinaturaId,
            'status' => 'ativa',
            'proximo_vencimento' => $vencimento,
            'link_pagamento' => $link,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($link !== null) {
            $this->guardarPagamento($id, (string) $conta->id, null, (int) $centavos, 'pendente', $vencimento->toDateString(), $link);
        }

        return ['id' => $id, 'link' => $link];
    }

    public function cancelar(string $id): void
    {
        $assinatura = DB::table('assinaturas')->where('id', $id)->first();
        if ($assinatura === null) {
            throw new PedidoInvalido('nao_encontrado', 'Assinatura não encontrada.', 404);
        }
        if ($assinatura->status === 'ativa' && is_string($assinatura->asaas_assinatura_id) && $assinatura->asaas_assinatura_id !== '') {
            $this->asaas->enviar('DELETE', '/subscriptions/'.$assinatura->asaas_assinatura_id);
        }
        DB::table('assinaturas')->where('id', $id)->update(['status' => 'cancelada', 'updated_at' => now()]);
    }

    public function reenviar(string $id): string
    {
        $assinatura = DB::table('assinaturas')->where('id', $id)->first();
        if ($assinatura === null || ! is_string($assinatura->asaas_assinatura_id) || $assinatura->asaas_assinatura_id === '') {
            throw new PedidoInvalido('nao_encontrado', 'Assinatura não encontrada.', 404);
        }
        $link = $this->linkAberto($assinatura->asaas_assinatura_id);
        if ($link === null) {
            throw new PedidoInvalido('asaas', 'O Asaas ainda não gerou o link desta cobrança.', 502);
        }
        DB::table('assinaturas')->where('id', $id)->update(['link_pagamento' => $link, 'updated_at' => now()]);

        return $link;
    }

    /** @param array<string, mixed> $payload */
    public function receber(array $payload): string
    {
        $eventoId = $payload['id'] ?? null;
        $nome = $payload['event'] ?? null;
        if (! is_string($eventoId) || $eventoId === '' || strlen($eventoId) > 100 || ! is_string($nome)) {
            throw new PedidoInvalido('formato_invalido', 'Evento do Asaas incompleto.');
        }
        if (DB::table('cobranca_eventos')->where('evento_id', $eventoId)->exists()) {
            return 'repetido';
        }
        $pagamento = is_array($payload['payment'] ?? null) ? $payload['payment'] : null;
        $assinaturaAsaas = is_array($payload['subscription'] ?? null) ? $payload['subscription'] : null;
        $contaId = $this->contaDoEvento($pagamento, $assinaturaAsaas);
        $jaPago = is_array($pagamento) && $this->jaConfirmado((string) ($pagamento['id'] ?? ''));
        $this->registrarPagamentoDoEvento($pagamento, $contaId, $nome);

        if (in_array($nome, self::PAGO, true) && is_array($pagamento)) {
            if ($jaPago) {
                $this->marcarEvento($eventoId, 'pagamento_confirmado', $contaId, 'repetido');

                return 'repetido';
            }
            $traduzido = $this->traduzirPago($pagamento, $eventoId, $contaId);
            if ($traduzido === null) {
                $this->marcarEvento($eventoId, 'pagamento_confirmado', $contaId, 'ignorado');

                return 'ignorado';
            }

            return $this->aplicar($traduzido);
        }
        if ($nome === 'PAYMENT_OVERDUE' && is_string($contaId)) {
            return $this->aplicar([
                'evento_id' => $eventoId,
                'tipo' => 'pagamento_atrasado',
                'conta_id' => $contaId,
            ]);
        }
        if (in_array($nome, ['SUBSCRIPTION_INACTIVATED', 'SUBSCRIPTION_DELETED'], true) && is_string($contaId)) {
            $asaasId = is_array($assinaturaAsaas) ? (string) ($assinaturaAsaas['id'] ?? '') : (string) ($pagamento['subscription'] ?? '');
            if ($asaasId !== '') {
                DB::table('assinaturas')->where('asaas_assinatura_id', $asaasId)->update(['status' => 'cancelada', 'updated_at' => now()]);
            }

            return $this->aplicar([
                'evento_id' => $eventoId,
                'tipo' => 'assinatura_cancelada',
                'conta_id' => $contaId,
            ]);
        }
        $this->marcarEvento($eventoId, substr($nome, 0, 40), $contaId, 'ignorado');

        return 'ignorado';
    }

    /** @param array<string, mixed> $pagamento */
    private function traduzirPago(array $pagamento, string $eventoId, ?string $contaId): ?array
    {
        if (! is_string($contaId)) {
            return null;
        }
        $assinatura = $this->assinaturaPorAsaas((string) ($pagamento['subscription'] ?? ''), $contaId);
        if ($assinatura === null || ! is_string($pagamento['dueDate'] ?? null)) {
            return null;
        }
        try {
            $vencimento = Carbon::parse($pagamento['dueDate']);
        } catch (\Throwable) {
            return null;
        }
        $ate = $assinatura->ciclo === 'anual' ? $vencimento->copy()->addYear() : $vencimento->copy()->addMonth();
        DB::table('pagamentos')->where('asaas_pagamento_id', (string) ($pagamento['id'] ?? ''))->update([
            'status' => 'confirmado',
            'pago_em' => now(),
            'updated_at' => now(),
        ]);
        // Pagamento atrasado de uma cobrança antiga não puxa o vencimento para trás.
        $atual = $assinatura->proximo_vencimento === null ? null : Carbon::parse($assinatura->proximo_vencimento);
        if ($atual === null || $ate->greaterThan($atual)) {
            DB::table('assinaturas')->where('id', $assinatura->id)->update([
                'proximo_vencimento' => $ate,
                'updated_at' => now(),
            ]);
        }

        return [
            'evento_id' => $eventoId,
            'tipo' => 'pagamento_confirmado',
            'conta_id' => $contaId,
            'plano_id' => (string) $assinatura->plano_id,
            'valido_ate' => $ate->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $evento */
    private function aplicar(array $evento): string
    {
        try {
            return $this->cobranca->aplicar($evento);
        } catch (UniqueConstraintViolationException) {
            return 'repetido';
        }
    }

    /** @param array<string, mixed>|null $pagamento @param array<string, mixed>|null $assinatura */
    private function contaDoEvento(?array $pagamento, ?array $assinatura): ?string
    {
        foreach ([$pagamento, $assinatura] as $origem) {
            $ref = is_array($origem) ? ($origem['externalReference'] ?? null) : null;
            if (is_string($ref) && DB::table('contas')->where('id', $ref)->exists()) {
                return $ref;
            }
        }
        $asaasId = is_array($assinatura) ? (string) ($assinatura['id'] ?? '') : (string) ($pagamento['subscription'] ?? '');
        if ($asaasId === '') {
            return null;
        }
        $conta = DB::table('assinaturas')->where('asaas_assinatura_id', $asaasId)->value('conta_id');

        return is_string($conta) ? $conta : null;
    }

    private function assinaturaPorAsaas(string $asaasId, string $contaId): ?object
    {
        if ($asaasId !== '') {
            // Assinatura que o Broquel não criou (ou de outra conta) não estende plano nenhum.
            return DB::table('assinaturas')->where('asaas_assinatura_id', $asaasId)->where('conta_id', $contaId)->first();
        }

        return DB::table('assinaturas')->where('conta_id', $contaId)->where('status', 'ativa')->first();
    }

    /** @param array<string, mixed>|null $pagamento */
    private function registrarPagamentoDoEvento(?array $pagamento, ?string $contaId, string $evento): void
    {
        if (! is_array($pagamento) || ! is_string($contaId) || ! is_string($pagamento['id'] ?? null)) {
            return;
        }
        $status = match ($evento) {
            'PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED', 'PAYMENT_RECEIVED_IN_CASH' => 'confirmado',
            'PAYMENT_OVERDUE' => 'vencido',
            'PAYMENT_DELETED', 'PAYMENT_REFUNDED' => 'cancelado',
            default => 'pendente',
        };
        $assinatura = $this->assinaturaPorAsaas((string) ($pagamento['subscription'] ?? ''), $contaId);
        $valor = (int) round(((float) ($pagamento['value'] ?? 0)) * 100);
        $vencimento = is_string($pagamento['dueDate'] ?? null) ? $pagamento['dueDate'] : null;
        $link = self::linkSeguro($pagamento['invoiceUrl'] ?? null);
        $this->guardarPagamento($assinatura->id ?? null, $contaId, $pagamento['id'], $valor, $status, $vencimento, $link);
        if ($link !== null && $assinatura !== null && in_array($status, ['pendente', 'vencido'], true)) {
            DB::table('assinaturas')->where('id', $assinatura->id)->update(['link_pagamento' => $link, 'updated_at' => now()]);
        }
    }

    private function jaConfirmado(string $pagamentoId): bool
    {
        if ($pagamentoId === '') {
            return false;
        }

        return DB::table('pagamentos')->where('asaas_pagamento_id', $pagamentoId)->where('status', 'confirmado')->exists();
    }

    private function guardarPagamento(?string $assinaturaId, string $contaId, ?string $asaasId, int $valor, string $status, ?string $vencimento, ?string $link): void
    {
        $dados = [
            'assinatura_id' => $assinaturaId,
            'conta_id' => $contaId,
            'valor_centavos' => max(0, $valor),
            'status' => $status,
            'vencimento' => $vencimento,
            'link' => $link,
            'updated_at' => now(),
        ];
        if ($status === 'confirmado') {
            $dados['pago_em'] = now();
        }
        if ($asaasId === null) {
            $dados['created_at'] = now();
            DB::table('pagamentos')->insert($dados);

            return;
        }
        $existe = DB::table('pagamentos')->where('asaas_pagamento_id', $asaasId)->exists();
        if ($existe) {
            DB::table('pagamentos')->where('asaas_pagamento_id', $asaasId)->update($dados);

            return;
        }
        $dados['asaas_pagamento_id'] = $asaasId;
        $dados['created_at'] = now();
        DB::table('pagamentos')->insert($dados);
    }

    private function linkAberto(string $assinaturaAsaas): ?string
    {
        $lista = $this->asaas->enviar('GET', '/subscriptions/'.$assinaturaAsaas.'/payments');
        $cobrancas = is_array($lista['data'] ?? null) ? $lista['data'] : [];
        $escolhida = null;
        foreach ($cobrancas as $cobranca) {
            if (! is_array($cobranca)) {
                continue;
            }
            if (in_array($cobranca['status'] ?? '', ['PENDING', 'OVERDUE'], true)) {
                $escolhida = $cobranca;
                break;
            }
            $escolhida ??= $cobranca;
        }
        return self::linkSeguro(is_array($escolhida) ? ($escolhida['invoiceUrl'] ?? null) : null);
    }

    /**
     * O link vai parar num <a href> do painel. Só passa https de um domínio do Asaas,
     * para um evento forjado não plantar javascript: nem mandar o cliente para outro site.
     */
    public static function linkSeguro(mixed $link): ?string
    {
        if (! is_string($link) || $link === '' || strlen($link) > 500) {
            return null;
        }
        $partes = parse_url($link);
        $host = is_array($partes) ? strtolower((string) ($partes['host'] ?? '')) : '';
        if (! is_array($partes) || ($partes['scheme'] ?? '') !== 'https' || isset($partes['user']) || isset($partes['port'])
            || ($host !== 'asaas.com' && ! str_ends_with($host, '.asaas.com'))) {
            return null;
        }

        return $link;
    }

    private function marcarEvento(string $eventoId, string $tipo, ?string $contaId, string $resultado): void
    {
        try {
            DB::table('cobranca_eventos')->insert([
                'evento_id' => $eventoId,
                'tipo' => substr($tipo, 0, 40),
                'conta_id' => $contaId,
                'resultado' => $resultado,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Outro processo já registrou o evento.
        }
    }

    /**
     * @param  list<array<string, mixed>>  $cofres
     * @param  list<array<string, mixed>>  $pagamentos
     */
    private function status(array $cofres, array $pagamentos, ?object $assinatura): string
    {
        if ($assinatura === null) {
            return 'sem_assinatura';
        }
        foreach ($cofres as $cofre) {
            if ($cofre['somente_leitura']) {
                return 'somente_leitura';
            }
            if (is_string($cofre['valido_ate']) && Carbon::parse($cofre['valido_ate'])->isPast()) {
                return 'carencia';
            }
        }
        foreach ($pagamentos as $pagamento) {
            if ($pagamento['status'] === 'vencido') {
                return 'vencido';
            }
        }

        return 'em_dia';
    }
}
