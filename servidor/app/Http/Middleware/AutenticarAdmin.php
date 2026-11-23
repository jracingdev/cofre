<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Excecoes\PedidoInvalido;
use App\Servicos\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AutenticarAdmin
{
    public function __construct(private readonly Admin $admin) {}

    public function handle(Request $pedido, Closure $proximo): Response
    {
        $bearer = $pedido->bearerToken();
        $peloCookie = ! is_string($bearer) || $bearer === '';
        $token = $peloCookie ? (string) $pedido->cookie(Admin::COOKIE, '') : $bearer;
        $sessao = $this->admin->sessaoValida($token);
        if ($sessao === null) {
            throw new PedidoInvalido('autenticacao_falhou', 'Sessão inválida.', 401);
        }
        if ($peloCookie && ! in_array($pedido->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $this->admin->exigirCsrf($pedido);
        }
        $pedido->attributes->set('admin_sessao', $sessao);

        return $proximo($pedido);
    }
}
