<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Excecoes\PedidoInvalido;
use App\Http\Controllers\Controller;
use App\Servicos\Admin;
use App\Servicos\Assinaturas;
use App\Servicos\Auditor;
use App\Servicos\Convites;
use App\Servicos\Planos;
use App\Suporte\Entrada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AdminController extends Controller
{
    public function __construct(
        private readonly Admin $admin,
        private readonly Planos $planos,
        private readonly Convites $convites,
        private readonly Auditor $auditor,
        private readonly Assinaturas $assinaturas,
    ) {}

    public function entrar(Request $pedido): JsonResponse
    {
        if ($pedido->cookies->has(Admin::COOKIE_CSRF)) {
            $this->admin->exigirCsrf($pedido);
        }
        $token = $pedido->input('token');
        if (is_string($token) && $token !== '' && ! $pedido->filled('usuario')) {
            if (strlen($token) > 100) {
                throw new PedidoInvalido('link_invalido', 'Link inválido ou vencido. Gere outro no servidor.', 401);
            }
            $dados = $this->admin->entrar($token, $pedido);
        } else {
            $dados = $this->admin->entrarComCredencial(
                is_string($pedido->input('usuario')) ? $pedido->input('usuario') : '',
                is_string($pedido->input('senha')) ? $pedido->input('senha') : '',
                is_string($pedido->input('codigo')) ? $pedido->input('codigo') : '',
                $pedido,
            );
        }
        $resposta = response()->json($dados);
        foreach ($this->admin->cookiesDeSessao($dados['token'], $pedido) as $cookie) {
            $resposta = $resposta->withCookie($cookie);
        }

        return $resposta;
    }

    public function sair(Request $pedido): JsonResponse
    {
        $this->admin->sair((string) $pedido->attributes->get('admin_sessao'));
        $resposta = response()->json(['ok' => true]);
        foreach ($this->admin->cookiesApagados($pedido) as $cookie) {
            $resposta = $resposta->withCookie($cookie);
        }

        return $resposta;
    }

    public function resumo(): JsonResponse
    {
        return response()->json($this->admin->resumo());
    }

    public function cofres(): JsonResponse
    {
        return response()->json(['cofres' => $this->admin->cofres()]);
    }

    public function convites(): JsonResponse
    {
        return response()->json(['convites' => $this->admin->convites()]);
    }

    public function criarConvite(Request $pedido): JsonResponse
    {
        $plano = (string) $pedido->input('plano_id', 'completo');
        $usos = min(1000, max(1, (int) $pedido->input('usos', 1)));
        $dias = (int) $pedido->input('dias', 30);
        $obs = $pedido->input('observacao');
        $codigo = $this->convites->criar($plano, $usos, $dias > 0 ? min($dias, 365) : null, is_string($obs) && $obs !== '' ? $obs : null);
        $this->auditor->registrar(null, 'admin.convite', 'criado', $pedido);

        return response()->json(['codigo' => $codigo], 201);
    }

    public function encerrarConvite(Request $pedido, int $id): JsonResponse
    {
        $this->admin->encerrarConvite($id);
        $this->auditor->registrar(null, 'admin.convite', 'encerrado', $pedido);

        return response()->json(['ok' => true]);
    }

    public function plano(Request $pedido, string $id): JsonResponse
    {
        $id = $this->cofre($id);
        $ate = $pedido->input('valido_ate');
        try {
            $validoAte = is_string($ate) && $ate !== '' ? Carbon::parse($ate)->endOfDay() : null;
        } catch (\Throwable) {
            throw new PedidoInvalido('formato_invalido', 'Data inválida.');
        }
        $this->planos->definir($id, (string) $pedido->input('plano_id'), $validoAte);
        $this->auditor->registrar($id, 'admin.plano', 'ok', $pedido);

        return response()->json(['situacao' => $this->planos->situacao($id)]);
    }

    public function bloqueio(Request $pedido, string $id): JsonResponse
    {
        $id = $this->cofre($id);
        $this->planos->bloquear($id, $pedido->boolean('bloquear'));
        $this->auditor->registrar($id, 'admin.bloqueio', $pedido->boolean('bloquear') ? 'sim' : 'nao', $pedido);

        return response()->json(['situacao' => $this->planos->situacao($id)]);
    }

    public function planos(): JsonResponse
    {
        return response()->json(['planos' => $this->planos->listar()]);
    }

    public function criarPlano(Request $pedido): JsonResponse
    {
        $plano = $this->planos->gravar($pedido->all());
        $this->auditor->registrar(null, 'admin.plano', 'criado', $pedido);

        return response()->json($plano, 201);
    }

    public function editarPlano(Request $pedido, string $id): JsonResponse
    {
        $plano = $this->planos->gravar($pedido->all(), $id);
        $this->auditor->registrar(null, 'admin.plano', 'editado', $pedido);

        return response()->json($plano);
    }

    public function desativarPlano(Request $pedido, string $id): JsonResponse
    {
        $this->planos->desativar($id);
        $this->auditor->registrar(null, 'admin.plano', 'desativado', $pedido);

        return response()->json(['ok' => true]);
    }

    public function apagarPlano(Request $pedido, string $id): JsonResponse
    {
        $this->planos->apagar($id);
        $this->auditor->registrar(null, 'admin.plano', 'apagado', $pedido);

        return response()->json(['ok' => true]);
    }

    public function cobrancas(): JsonResponse
    {
        return response()->json($this->assinaturas->painel());
    }

    public function criarCobranca(Request $pedido): JsonResponse
    {
        $criada = $this->assinaturas->criar($pedido->all());
        $this->auditor->registrar(null, 'admin.assinatura', 'criada', $pedido);

        return response()->json($criada, 201);
    }

    public function cancelarCobranca(Request $pedido, string $id): JsonResponse
    {
        $this->assinaturas->cancelar($id);
        $this->auditor->registrar(null, 'admin.assinatura', 'cancelada', $pedido);

        return response()->json(['ok' => true]);
    }

    public function reenviarLink(Request $pedido, string $id): JsonResponse
    {
        $link = $this->assinaturas->reenviar($id);
        $this->auditor->registrar(null, 'admin.cobranca', 'link', $pedido);

        return response()->json(['link' => $link]);
    }

    private function cofre(string $id): string
    {
        $id = Entrada::hex($id, 16);
        if (! DB::table('cofres')->where('id', $id)->exists()) {
            throw new PedidoInvalido('nao_encontrado', 'Cofre não encontrado.', 404);
        }

        return $id;
    }
}
