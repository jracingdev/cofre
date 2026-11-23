<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CobrancaController;
use App\Http\Controllers\Api\CofreController;
use App\Http\Controllers\Api\ContaController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\SegurancaController;
use Illuminate\Support\Facades\Route;

Route::post('/cofre', [CofreController::class, 'criar'])->middleware('throttle:auth');
Route::get('/cofre/{id}', [CofreController::class, 'mostrar'])->middleware('throttle:auth');

Route::post('/auth/desafio', [AuthController::class, 'desafio'])->middleware('throttle:auth');
Route::post('/auth/responder', [AuthController::class, 'responder'])->middleware('throttle:auth');

Route::middleware('token:pre')->group(function () {
    Route::post('/auth/totp', [AuthController::class, 'totp'])->middleware('throttle:auth');
    Route::post('/auth/recuperacao', [AuthController::class, 'recuperacao'])->middleware('throttle:auth');
    Route::post('/webauthn/login/opcoes', [SegurancaController::class, 'opcoesLogin']);
    Route::post('/webauthn/login', [SegurancaController::class, 'confirmarLogin'])->middleware('throttle:auth');
});

Route::middleware('token:sessao')->group(function () {
    Route::put('/cofre', [CofreController::class, 'atualizar']);
    Route::put('/cofre/rede', [CofreController::class, 'rede']);
    Route::get('/plano', [ContaController::class, 'uso']);
    Route::post('/cofre/conta', [ContaController::class, 'vincular'])->middleware('throttle:auth');
    Route::get('/itens', [ItemController::class, 'index']);
    Route::put('/itens/{id}', [ItemController::class, 'gravar']);
    Route::get('/sessoes', [AuthController::class, 'sessoes']);
    Route::delete('/sessoes/{id}', [AuthController::class, 'revogar']);
    Route::post('/auth/sair', [AuthController::class, 'sair']);
    Route::post('/totp/iniciar', [SegurancaController::class, 'iniciarTotp']);
    Route::post('/totp/confirmar', [SegurancaController::class, 'confirmarTotp'])->middleware('throttle:auth');
    Route::delete('/totp', [SegurancaController::class, 'desligarTotp'])->middleware('throttle:auth');
    Route::post('/webauthn/registro/opcoes', [SegurancaController::class, 'opcoesRegistro']);
    Route::post('/webauthn/registro', [SegurancaController::class, 'confirmarRegistro'])->middleware('throttle:auth');
});

// Conta do SaaS: plano, cobrança e exclusão. Não abre o cofre.
Route::post('/conta/link', [ContaController::class, 'link'])->middleware('throttle:auth');
Route::post('/conta/entrar', [ContaController::class, 'entrar'])->middleware('throttle:auth');
Route::middleware('conta')->group(function () {
    Route::get('/conta', [ContaController::class, 'mostrar']);
    Route::delete('/conta', [ContaController::class, 'excluir'])->middleware('throttle:auth');
    Route::post('/conta/manter', [ContaController::class, 'manter']);
    Route::post('/conta/sair', [ContaController::class, 'sair']);
});

// Gateway de pagamento. O formato neutro fica desligado sem BROQUEL_COBRANCA_SEGREDO.
// O webhook do Asaas autentica pelo asaas-access-token e traduz para esse formato.
Route::post('/cobranca/webhook', [CobrancaController::class, 'webhook']);
Route::post('/cobranca/asaas', [CobrancaController::class, 'asaas']);

// Painel administrativo. A entrada é um link gerado por `php artisan broquel:admin` no servidor.
Route::post('/admin/entrar', [AdminController::class, 'entrar'])->middleware('throttle:auth');
Route::middleware('admin')->prefix('admin')->group(function () {
    Route::post('/sair', [AdminController::class, 'sair']);
    Route::get('/resumo', [AdminController::class, 'resumo']);
    Route::get('/cofres', [AdminController::class, 'cofres']);
    Route::get('/convites', [AdminController::class, 'convites']);
    Route::post('/convites', [AdminController::class, 'criarConvite']);
    Route::delete('/convites/{id}', [AdminController::class, 'encerrarConvite'])->whereNumber('id');
    Route::put('/cofres/{id}/plano', [AdminController::class, 'plano']);
    Route::put('/cofres/{id}/bloqueio', [AdminController::class, 'bloqueio']);
    Route::get('/planos', [AdminController::class, 'planos']);
    Route::post('/planos', [AdminController::class, 'criarPlano']);
    Route::put('/planos/{id}', [AdminController::class, 'editarPlano']);
    Route::post('/planos/{id}/desativar', [AdminController::class, 'desativarPlano']);
    Route::delete('/planos/{id}', [AdminController::class, 'apagarPlano']);
    Route::get('/cobrancas', [AdminController::class, 'cobrancas']);
    Route::post('/cobrancas', [AdminController::class, 'criarCobranca']);
    Route::post('/cobrancas/{id}/cancelar', [AdminController::class, 'cancelarCobranca']);
    Route::post('/cobrancas/{id}/link', [AdminController::class, 'reenviarLink']);
});
