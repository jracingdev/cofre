<?php

declare(strict_types=1);

namespace App\Servicos;

use App\Excecoes\PedidoInvalido;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Plano, limites e uso de cada cofre. Só conta linhas e bytes cifrados, nunca lê conteúdo. */
final class Planos
{
    /** @return array{id: string, nome: string, max_itens: int|null, max_bytes: int|null, max_aparelhos: int|null} */
    public function plano(string $planoId): array
    {
        $linha = DB::table('planos')->where('id', $planoId)->first();
        if ($linha === null) {
            throw new PedidoInvalido('plano_invalido', 'Plano desconhecido.');
        }

        return [
            'id' => (string) $linha->id,
            'nome' => (string) $linha->nome,
            'max_itens' => $linha->max_itens === null ? null : (int) $linha->max_itens,
            'max_bytes' => $linha->max_bytes === null ? null : (int) $linha->max_bytes,
            'max_aparelhos' => $linha->max_aparelhos === null ? null : (int) $linha->max_aparelhos,
        ];
    }

    /** @return array{plano: array<string, mixed>, valido_ate: string|null, bloqueado: bool, somente_leitura: bool} */
    public function situacao(string $cofreId): array
    {
        $linha = DB::table('cofre_planos')->where('cofre_id', $cofreId)->first();
        $planoId = $linha?->plano_id ?? (string) config('broquel.plano_sem_registro');
        $validoAte = $linha?->valido_ate ? Carbon::parse($linha->valido_ate) : null;
        $bloqueado = (bool) ($linha?->bloqueado ?? false);
        $vencido = $validoAte !== null
            && $validoAte->copy()->addDays((int) config('broquel.carencia_dias'))->isPast();

        return [
            'plano' => $this->plano($planoId),
            'valido_ate' => $validoAte?->toIso8601String(),
            'bloqueado' => $bloqueado,
            'somente_leitura' => $bloqueado || $vencido,
        ];
    }

    public function definir(string $cofreId, string $planoId, ?Carbon $validoAte): void
    {
        $this->plano($planoId);
        DB::table('cofre_planos')->updateOrInsert(
            ['cofre_id' => $cofreId],
            ['plano_id' => $planoId, 'valido_ate' => $validoAte, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** @return list<array<string, mixed>> */
    public function listar(): array
    {
        return DB::table('planos')->orderBy('nome')->get()->map(fn ($p) => $this->apresentar($p))->all();
    }

    /** @param array<string, mixed> $dados @return array<string, mixed> */
    public function gravar(array $dados, ?string $idExistente = null): array
    {
        $id = $idExistente ?? $this->idNovo((string) ($dados['id'] ?? ''));
        if ($idExistente !== null && DB::table('planos')->where('id', $id)->doesntExist()) {
            throw new PedidoInvalido('plano_invalido', 'Plano desconhecido.', 404);
        }
        if ($idExistente === null && DB::table('planos')->where('id', $id)->exists()) {
            throw new PedidoInvalido('plano_existente', 'Já existe um plano com esse identificador.', 409);
        }
        $nome = trim((string) ($dados['nome'] ?? ''));
        if ($nome === '' || strlen($nome) > 60) {
            throw new PedidoInvalido('formato_invalido', 'O nome do plano precisa ter de 1 a 60 caracteres.');
        }
        $linha = [
            'nome' => $nome,
            'max_itens' => $this->limite($dados['max_itens'] ?? null, 'itens'),
            'max_bytes' => $this->limite($dados['max_bytes'] ?? null, 'bytes'),
            'max_aparelhos' => $this->limite($dados['max_aparelhos'] ?? null, 'aparelhos'),
            'preco_centavos' => $this->centavos($dados['preco_mensal'] ?? 0),
            'preco_anual_centavos' => $this->centavosOpcional($dados['preco_anual'] ?? null),
            'publico' => (bool) ($dados['publico'] ?? false),
            'ativo' => array_key_exists('ativo', $dados) ? (bool) $dados['ativo'] : true,
            'updated_at' => now(),
        ];
        if ($idExistente === null) {
            $linha['id'] = $id;
            $linha['created_at'] = now();
            DB::table('planos')->insert($linha);
        } else {
            DB::table('planos')->where('id', $id)->update($linha);
        }

        return $this->apresentar(DB::table('planos')->where('id', $id)->first());
    }

    public function desativar(string $id): void
    {
        if (DB::table('planos')->where('id', $id)->doesntExist()) {
            throw new PedidoInvalido('plano_invalido', 'Plano desconhecido.', 404);
        }
        DB::table('planos')->where('id', $id)->update(['ativo' => false, 'updated_at' => now()]);
    }

    public function apagar(string $id): void
    {
        if (in_array($id, ['ilimitado', 'gratis', 'completo'], true)) {
            throw new PedidoInvalido('plano_protegido', 'Esse plano faz parte do Broquel. Desative em vez de apagar.', 409);
        }
        if (DB::table('planos')->where('id', $id)->doesntExist()) {
            throw new PedidoInvalido('plano_invalido', 'Plano desconhecido.', 404);
        }
        $emUso = DB::table('cofre_planos')->where('plano_id', $id)->exists()
            || DB::table('convites')->where('plano_id', $id)->exists()
            || DB::table('assinaturas')->where('plano_id', $id)->exists();
        if ($emUso) {
            throw new PedidoInvalido('plano_em_uso', 'Plano em uso não pode ser apagado. Desative.', 409);
        }
        DB::table('planos')->where('id', $id)->delete();
    }

    public function bloquear(string $cofreId, bool $bloquear): void
    {
        $atual = DB::table('cofre_planos')->where('cofre_id', $cofreId)->first();
        if ($atual === null) {
            $this->definir($cofreId, (string) config('broquel.plano_sem_registro'), null);
        }
        DB::table('cofre_planos')->where('cofre_id', $cofreId)->update(['bloqueado' => $bloquear, 'updated_at' => now()]);
    }

    /** @return array{itens: int, bytes: int, aparelhos: int} */
    public function uso(string $cofreId): array
    {
        $itens = DB::table('itens')->where('cofre_id', $cofreId)->where('apagado', false);

        return [
            'itens' => (int) (clone $itens)->count(),
            'bytes' => (int) DB::table('itens')->where('cofre_id', $cofreId)->sum(DB::raw('LENGTH(blob_b64)')),
            'aparelhos' => $this->aparelhos($cofreId),
        ];
    }

    /**
     * Chamado antes de gravar um item.
     * $tamanho é o tamanho do blob em base64; $tamanhoAnterior é o do item atual (0 se novo).
     */
    public function exigirGravacao(string $cofreId, bool $novo, bool $apagado, int $tamanho, int $tamanhoAnterior): void
    {
        $situacao = $this->situacao($cofreId);
        if ($situacao['somente_leitura']) {
            throw new PedidoInvalido('somente_leitura', 'O cofre está somente leitura. Regularize o plano para voltar a gravar.', 403);
        }
        $plano = $situacao['plano'];
        if ($plano['max_itens'] !== null && $novo && ! $apagado) {
            $ativos = DB::table('itens')->where('cofre_id', $cofreId)->where('apagado', false)->count();
            if ($ativos >= $plano['max_itens']) {
                throw new PedidoInvalido('limite_excedido', 'O plano chegou ao número máximo de itens.', 403);
            }
        }
        if ($plano['max_bytes'] !== null && $tamanho > $tamanhoAnterior) {
            $usados = (int) DB::table('itens')->where('cofre_id', $cofreId)->sum(DB::raw('LENGTH(blob_b64)'));
            if ($usados - $tamanhoAnterior + $tamanho > $plano['max_bytes']) {
                throw new PedidoInvalido('limite_excedido', 'O plano chegou ao espaço máximo.', 403);
            }
        }
    }

    /** Chamado antes de abrir sessão. Aparelho já conhecido sempre entra. */
    public function exigirAparelho(string $cofreId, string $aparelhoId): void
    {
        $plano = $this->situacao($cofreId)['plano'];
        if ($plano['max_aparelhos'] === null) {
            return;
        }
        $conhecido = $this->consultaAparelhos($cofreId)->where('aparelho_id', $aparelhoId)->exists();
        if (! $conhecido && $this->aparelhos($cofreId) >= $plano['max_aparelhos']) {
            throw new PedidoInvalido('limite_aparelhos', 'O plano chegou ao número máximo de aparelhos. Saia de um aparelho antigo para entrar neste.', 403);
        }
    }

    /** @return array<string, mixed> */
    private function apresentar(object $p): array
    {
        return [
            'id' => (string) $p->id,
            'nome' => (string) $p->nome,
            'max_itens' => $p->max_itens === null ? null : (int) $p->max_itens,
            'max_bytes' => $p->max_bytes === null ? null : (int) $p->max_bytes,
            'max_aparelhos' => $p->max_aparelhos === null ? null : (int) $p->max_aparelhos,
            'preco_centavos' => (int) $p->preco_centavos,
            'preco_anual_centavos' => $p->preco_anual_centavos === null ? null : (int) $p->preco_anual_centavos,
            'publico' => (bool) $p->publico,
            'ativo' => (bool) ($p->ativo ?? true),
        ];
    }

    private function idNovo(string $id): string
    {
        $id = strtolower(trim($id));
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $id) !== 1) {
            throw new PedidoInvalido('formato_invalido', 'O identificador do plano usa letras minúsculas, números e hífen, de 2 a 32 caracteres.');
        }

        return $id;
    }

    private function limite(mixed $valor, string $campo): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! is_numeric($valor) || (int) $valor < 0) {
            throw new PedidoInvalido('formato_invalido', 'Limite de '.$campo.' inválido.');
        }

        return (int) $valor;
    }

    private function centavos(mixed $valor): int
    {
        $centavos = $this->centavosOpcional($valor);

        return $centavos ?? 0;
    }

    private function centavosOpcional(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $texto = str_replace(',', '.', trim((string) $valor));
        if (preg_match('/^\d+(\.\d{1,2})?$/', $texto) !== 1) {
            throw new PedidoInvalido('formato_invalido', 'Preço inválido. Use reais, por exemplo 19,90.');
        }
        $centavos = (int) round(((float) $texto) * 100);
        if ($centavos > 10_000_000) {
            throw new PedidoInvalido('formato_invalido', 'Preço acima do limite.');
        }

        return $centavos;
    }

    private function aparelhos(string $cofreId): int
    {
        return (int) $this->consultaAparelhos($cofreId)->distinct()->count('aparelho_id');
    }

    private function consultaAparelhos(string $cofreId): Builder
    {
        return DB::table('sessoes')
            ->where('cofre_id', $cofreId)
            ->where('tipo', 'sessao')
            ->whereNull('revogada_em')
            ->where('created_at', '>=', now()->subDays((int) config('broquel.aparelhos_janela_dias')));
    }
}
