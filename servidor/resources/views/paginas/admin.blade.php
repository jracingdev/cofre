@extends('paginas.base')
@section('titulo', 'Admin')
@section('conteudo')
  <h1>Admin do Broquel</h1>
  <p class="mudo">Planos, convites e uso. O painel não vê conteúdo de cofre: só contagens e bytes cifrados.</p>

  <div id="mensagem" role="alert" aria-live="assertive"></div>

  <section id="fora" class="painel" hidden>
    <h2>Entrar</h2>
    <p>Use o usuário e a senha do administrador, e o código do aplicativo autenticador.</p>
    <form id="formEntrar" method="post" action="/admin" autocomplete="on">
      <label class="campo" for="usuario"><span>Usuário ou e-mail</span>
        <input id="usuario" name="username" type="text" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" required autofocus>
      </label>
      <label class="campo" for="senha"><span>Senha</span>
        <input id="senha" name="password" type="password" autocomplete="current-password" required>
      </label>
      <label class="campo" for="codigo"><span>Código autenticador</span>
        <input id="codigo" name="one-time-code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required>
      </label>
      <button class="botao botao-principal" type="submit">Entrar</button>
    </form>
    <p class="mudo">Se perder o acesso, no servidor rode <code>php artisan broquel:admin</code>. O link vale 10 minutos e uma vez só.</p>
  </section>

  <section id="painel" hidden>
    <div class="painel">
      <h2>Resumo</h2>
      <p id="resumo"></p>
      <button id="atualizar" class="botao botao-vidro" type="button">Atualizar</button>
      <button id="sair" class="botao botao-vidro" type="button">Sair</button>
    </div>

    <div class="painel">
      <h2>Novo convite</h2>
      <label class="campo"><span>Plano</span><select id="convPlano"></select></label>
      <label class="campo"><span>Usos</span><input id="convUsos" type="number" min="1" max="1000" value="1"></label>
      <label class="campo"><span>Validade em dias (0 = sem validade)</span><input id="convDias" type="number" min="0" max="365" value="30"></label>
      <label class="campo"><span>Observação (para quem é)</span><input id="convObs" type="text" maxlength="80"></label>
      <button id="criarConvite" class="botao botao-principal" type="button">Gerar convite</button>
      <p id="codigoNovo" class="aviso" hidden></p>
    </div>

    <div class="painel">
      <h2>Convites</h2>
      <div class="rolar"><table class="tabela"><thead><tr><th>Plano</th><th>Usos</th><th>Vence</th><th>Observação</th><th></th></tr></thead><tbody id="convites"></tbody></table></div>
    </div>

    <div class="painel">
      <h2>Cofres</h2>
      <div class="rolar"><table class="tabela"><thead><tr><th>Cofre</th><th>Conta</th><th>Plano</th><th>Uso</th><th>Validade</th><th>Ações</th></tr></thead><tbody id="cofres"></tbody></table></div>
    </div>
  </section>
@endsection
