<?php

declare(strict_types=1);

namespace App\Servicos;

use App\Excecoes\PedidoInvalido;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Painel administrativo. Vê contagens e planos, nunca conteúdo de cofre.
 * A entrada normal é usuário, senha e TOTP. O link de `broquel:admin` continua como recuperação.
 */
final class Admin
{
    public const LINK_MINUTOS = 10;

    public const SESSAO_MINUTOS = 30;

    public const COOKIE = 'broquel_admin';

    public const COOKIE_CSRF = 'broquel_admin_csrf';

    private const TENTATIVAS = 5;

    private const BLOQUEIO_SEGUNDOS = 900;

    public function __construct(
        private readonly Tokens $tokens,
        private readonly Planos $planos,
        private readonly Auditor $auditor,
    ) {}

    public function novoLink(): string
    {
        // Links antigos não usados deixam de valer.
        DB::table('admin_tokens')->where('tipo', 'link')->whereNull('usado_em')->delete();
        $token = $this->tokens->novo();
        DB::table('admin_tokens')->insert([
            'id' => (string) Str::uuid(),
            'token_hash' => $this->tokens->hash($token),
            'tipo' => 'link',
            'expira_em' => now()->addMinutes(self::LINK_MINUTOS),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return rtrim((string) config('app.url'), '/').'/admin#t='.$token;
    }

    /** @return array{token: string, expira_em: string} */
    public function entrar(string $token, Request $pedido): array
    {
        $hash = $this->tokens->hash($token);

        return DB::transaction(function () use ($hash, $pedido) {
            $link = DB::table('admin_tokens')->where('token_hash', $hash)->where('tipo', 'link')->lockForUpdate()->first();
            if ($link === null || $link->usado_em !== null || now()->greaterThan(Carbon::parse($link->expira_em))) {
                $this->auditor->registrar(null, 'admin.falha', 'link', $pedido);
                throw new PedidoInvalido('link_invalido', 'Link inválido ou vencido. Gere outro no servidor.', 401);
            }
            DB::table('admin_tokens')->where('id', $link->id)->update(['usado_em' => now(), 'ip' => $pedido->ip(), 'updated_at' => now()]);

            return $this->abrirSessao($pedido);
        });
    }

    /**
     * Grava ou troca a credencial. O código confirma que o TOTP foi parar no aplicativo,
     * mas não é consumido: ainda vale uma vez no navegador, neste período.
     */
    public function definirCredencial(string $usuario, string $senha, string $segredoTotp, string $codigo): void
    {
        $usuario = $this->normalizarUsuario($usuario);
        if ($usuario === '') {
            throw new PedidoInvalido('formato_invalido', 'Usuário inválido. Use um e-mail ou um nome de 3 a 64 caracteres.');
        }
        if (strlen($senha) < 12 || strlen($senha) > 200) {
            throw new PedidoInvalido('formato_invalido', 'A senha precisa ter entre 12 e 200 caracteres.');
        }
        $segredo = strtoupper(preg_replace('/\s+/', '', $segredoTotp) ?? '');
        if (! $this->codigoConfere($segredo, $codigo)) {
            throw new PedidoInvalido('codigo_invalido', 'Código inválido. Confira o relógio do aplicativo autenticador.');
        }
        $dados = [
            'senha_hash' => password_hash($senha, PASSWORD_ARGON2ID, $this->parametrosArgon()),
            'totp_segredo' => encrypt($segredo),
            'ultimo_passo' => null,
            'updated_at' => now(),
        ];
        $atual = DB::table('admins')->where('usuario', $usuario)->first();
        if ($atual === null) {
            $dados['id'] = (string) Str::uuid();
            $dados['usuario'] = $usuario;
            $dados['created_at'] = now();
            DB::table('admins')->insert($dados);

            return;
        }
        DB::table('admins')->where('id', $atual->id)->update($dados);
    }

    public function gerarSegredoTotp(): string
    {
        return TOTP::generate()->getSecret();
    }

    public function uriTotp(string $usuario, string $segredo): string
    {
        $totp = TOTP::create($segredo);
        $totp->setLabel($usuario);
        $totp->setIssuer('Broquel');

        return $totp->getProvisioningUri();
    }

    /** @return array{token: string, expira_em: string} */
    public function entrarComCredencial(string $usuario, string $senha, string $codigo, Request $pedido): array
    {
        $usuario = $this->normalizarUsuario($usuario);
        $chaveIp = 'admin-entrada:ip:'.substr((string) $pedido->ip(), 0, 45);
        $chaveUsuario = 'admin-entrada:usuario:'.bin2hex(sodium_crypto_generichash($usuario, '', 32));
        if (RateLimiter::tooManyAttempts($chaveIp, self::TENTATIVAS) || RateLimiter::tooManyAttempts($chaveUsuario, self::TENTATIVAS)) {
            $this->auditor->registrar(null, 'admin.falha', 'bloqueio', $pedido);
            throw new PedidoInvalido('muitas_tentativas', 'Muitas tentativas. Espere 15 minutos.', 429);
        }
        if ($usuario === '' || $senha === '') {
            $this->falhar($chaveIp, $chaveUsuario, $pedido, 'senha');
            throw new PedidoInvalido('autenticacao_falhou', 'Usuário ou senha incorretos.', 401);
        }

        $admin = DB::table('admins')->where('usuario', $usuario)->first();
        $hash = $admin === null ? $this->hashFalso() : (string) $admin->senha_hash;
        if ($admin === null || ! password_verify($senha, $hash)) {
            $this->falhar($chaveIp, $chaveUsuario, $pedido, 'senha');
            throw new PedidoInvalido('autenticacao_falhou', 'Usuário ou senha incorretos.', 401);
        }
        $passo = $this->passoDoCodigo(decrypt($admin->totp_segredo), $codigo);
        if ($passo === null || ! $this->gastarPasso((string) $admin->id, $passo)) {
            $this->falhar($chaveIp, $chaveUsuario, $pedido, 'totp');
            throw new PedidoInvalido('codigo_invalido', 'Código inválido.', 401);
        }
        RateLimiter::clear($chaveIp);
        RateLimiter::clear($chaveUsuario);

        return $this->abrirSessao($pedido);
    }

    public function exigirCsrf(Request $pedido): void
    {
        $cookie = (string) $pedido->cookie(self::COOKIE_CSRF, '');
        $header = (string) $pedido->header('X-Broquel-Admin-Csrf', '');
        if ($cookie === '' || $header === '' || ! hash_equals($cookie, $header)) {
            throw new PedidoInvalido('csrf', 'Abra o painel de novo e tente outra vez.', 419);
        }
    }

    public function cookieCsrf(Request $pedido): Cookie
    {
        return $this->cookie(self::COOKIE_CSRF, bin2hex(random_bytes(32)), $pedido, false);
    }

    /** @return list<Cookie> */
    public function cookiesDeSessao(string $token, Request $pedido): array
    {
        return [
            $this->cookie(self::COOKIE, $token, $pedido, true),
            $this->cookieCsrf($pedido),
        ];
    }

    /** @return list<Cookie> */
    public function cookiesApagados(Request $pedido): array
    {
        return [
            $this->cookie(self::COOKIE, '', $pedido, true, -1),
            $this->cookie(self::COOKIE_CSRF, '', $pedido, false, -1),
        ];
    }

    public function sessaoValida(string $token): ?string
    {
        try {
            $hash = $this->tokens->hash($token);
        } catch (PedidoInvalido) {
            return null;
        }
        $linha = DB::table('admin_tokens')->where('token_hash', $hash)->where('tipo', 'sessao')->first();
        if ($linha === null || $linha->usado_em !== null || now()->greaterThan(Carbon::parse($linha->expira_em))) {
            return null;
        }

        return (string) $linha->id;
    }

    public function sair(string $sessaoId): void
    {
        DB::table('admin_tokens')->where('id', $sessaoId)->update(['usado_em' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, mixed> */
    public function resumo(): array
    {
        return [
            'cadastro' => (string) config('broquel.cadastro'),
            'cofres' => DB::table('cofres')->count(),
            'contas' => DB::table('contas')->count(),
            'exclusoes_agendadas' => DB::table('contas')->whereNotNull('excluir_em')->count(),
            'convites_ativos' => DB::table('convites')->whereColumn('usos', '<', 'usos_max')
                ->where(fn ($q) => $q->whereNull('expira_em')->orWhere('expira_em', '>', now()))->count(),
            'planos' => DB::table('planos')->orderBy('preco_centavos')->get()->map(fn ($p) => [
                'id' => $p->id, 'nome' => $p->nome, 'max_itens' => $p->max_itens,
                'max_bytes' => $p->max_bytes, 'max_aparelhos' => $p->max_aparelhos,
            ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function cofres(): array
    {
        $emails = DB::table('conta_cofres')->join('contas', 'contas.id', '=', 'conta_cofres.conta_id')
            ->pluck('contas.email', 'conta_cofres.cofre_id');

        return DB::table('cofres')->orderByDesc('created_at')->get(['id', 'created_at'])->map(fn ($c) => [
            'cofre_id' => $c->id,
            'criado_em' => Carbon::parse($c->created_at)->toIso8601String(),
            'email' => $emails[$c->id] ?? null,
            'situacao' => $this->planos->situacao($c->id),
            'uso' => $this->planos->uso($c->id),
        ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function convites(): array
    {
        return DB::table('convites')->orderByDesc('id')->limit(200)->get()->map(fn ($c) => [
            'id' => (int) $c->id,
            'plano_id' => $c->plano_id,
            'usos' => (int) $c->usos,
            'usos_max' => (int) $c->usos_max,
            'expira_em' => $c->expira_em === null ? null : Carbon::parse($c->expira_em)->toIso8601String(),
            'observacao' => $c->observacao,
            'criado_em' => Carbon::parse($c->created_at)->toIso8601String(),
        ])->all();
    }

    public function encerrarConvite(int $id): void
    {
        DB::table('convites')->where('id', $id)->update(['usos_max' => DB::raw('usos'), 'updated_at' => now()]);
    }

    /** @return array{token: string, expira_em: string} */
    private function abrirSessao(Request $pedido): array
    {
        $sessao = $this->tokens->novo();
        $expira = now()->addMinutes(self::SESSAO_MINUTOS);
        DB::table('admin_tokens')->insert([
            'id' => (string) Str::uuid(),
            'token_hash' => $this->tokens->hash($sessao),
            'tipo' => 'sessao',
            'expira_em' => $expira,
            'ip' => substr((string) $pedido->ip(), 0, 45),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->auditor->registrar(null, 'admin.entrou', 'ok', $pedido);

        return ['token' => $sessao, 'expira_em' => $expira->toIso8601String()];
    }

    private function falhar(string $chaveIp, string $chaveUsuario, Request $pedido, string $motivo): void
    {
        RateLimiter::hit($chaveIp, self::BLOQUEIO_SEGUNDOS);
        RateLimiter::hit($chaveUsuario, self::BLOQUEIO_SEGUNDOS);
        $this->auditor->registrar(null, 'admin.falha', $motivo, $pedido);
    }

    private function normalizarUsuario(string $usuario): string
    {
        $usuario = strtolower(trim($usuario));
        if ($usuario === '' || strlen($usuario) > 64) {
            return '';
        }
        if (str_contains($usuario, '@')) {
            return filter_var($usuario, FILTER_VALIDATE_EMAIL) !== false ? $usuario : '';
        }

        return preg_match('/^[a-z0-9][a-z0-9._-]{2,63}$/', $usuario) === 1 ? $usuario : '';
    }

    private function cookie(string $nome, string $valor, Request $pedido, bool $httpOnly, int $minutos = self::SESSAO_MINUTOS): Cookie
    {
        return cookie($nome, $valor, $minutos, '/', null, $pedido->isSecure(), $httpOnly, false, 'strict');
    }

    /** @return array{memory_cost: int, time_cost: int, threads: int} */
    private function parametrosArgon(): array
    {
        if (app()->runningUnitTests()) {
            return ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1];
        }

        // Piso recomendado pelo OWASP para Argon2id. A senha do cofre continua bem mais cara.
        return ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
    }

    private function hashFalso(): string
    {
        static $hash = null;

        return $hash ??= password_hash('broquel-admin-nao-e-a-senha', PASSWORD_ARGON2ID, $this->parametrosArgon());
    }

    private function codigoConfere(string $segredo, string $codigo): bool
    {
        try {
            return $this->passoDoCodigo($segredo, $codigo) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function passoDoCodigo(string $segredo, string $codigo): ?int
    {
        if (! preg_match('/^[0-9]{6}$/', $codigo)) {
            return null;
        }
        $totp = TOTP::create($segredo);
        $periodo = $totp->getPeriod();
        $agora = now()->getTimestamp();
        $passos = array_unique([
            intdiv($agora - 15, $periodo),
            intdiv($agora, $periodo),
            intdiv($agora + 15, $periodo),
        ]);
        $achado = null;
        foreach ($passos as $passo) {
            if (hash_equals($totp->at($passo * $periodo), $codigo)) {
                $achado = $passo;
            }
        }

        return $achado;
    }

    private function gastarPasso(string $adminId, int $passo): bool
    {
        return DB::table('admins')
            ->where('id', $adminId)
            ->where(function ($consulta) use ($passo): void {
                $consulta->whereNull('ultimo_passo')->orWhere('ultimo_passo', '<', $passo);
            })
            ->update(['ultimo_passo' => $passo, 'updated_at' => now()]) === 1;
    }
}
