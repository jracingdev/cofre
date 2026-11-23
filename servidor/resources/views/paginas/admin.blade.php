@extends('paginas.base')
@section('titulo', 'Admin')
@section('conteudo')
  <h1>Admin do Broquel</h1>
  <p class="mudo">Planos, cobranças, convites e uso. O painel não vê conteúdo de cofre: só contagens, preços e bytes cifrados.</p>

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
      <h2>Planos</h2>
      <form id="formPlano" autocomplete="off">
        <label class="campo" for="planoId"><span>Identificador</span><input id="planoId" type="text" maxlength="32" required></label>
        <label class="campo" for="planoNome"><span>Nome</span><input id="planoNome" type="text" maxlength="60" required></label>
        <label class="campo" for="planoMensal"><span>Preço mensal (R$)</span><input id="planoMensal" type="text" inputmode="decimal" value="0"></label>
        <label class="campo" for="planoAnual"><span>Preço anual (R$, vazio = sem anual)</span><input id="planoAnual" type="text" inputmode="decimal"></label>
        <label class="campo" for="planoItens"><span>Máximo de itens (vazio = ilimitado)</span><input id="planoItens" type="number" min="0"></label>
        <label class="campo" for="planoBytes"><span>Máximo de bytes cifrados (vazio = ilimitado)</span><input id="planoBytes" type="number" min="0"></label>
        <label class="campo" for="planoAparelhos"><span>Máximo de aparelhos (vazio = ilimitado)</span><input id="planoAparelhos" type="number" min="0"></label>
        <label class="marcar"><input id="planoPublico" type="checkbox"> <span>Público</span></label>
        <label class="marcar"><input id="planoAtivo" type="checkbox" checked> <span>Ativo</span></label>
        <button id="salvarPlano" class="botao botao-principal" type="submit">Salvar plano</button>
        <button id="limparPlano" class="botao botao-vidro" type="button">Novo</button>
      </form>
      <div class="rolar"><table class="tabela"><thead><tr><th>Plano</th><th>Preço</th><th>Limites</th><th>Público</th><th>Ativo</th><th></th></tr></thead><tbody id="planos"></tbody></table></div>
    </div>

    <div class="painel">
      <h2>Cobranças</h2>
      <p id="asaasAviso" class="aviso" hidden>O Asaas não está configurado. Defina ASAAS_API_KEY no servidor. O resto do painel continua funcionando.</p>
      <form id="formCobranca" autocomplete="off">
        <label class="campo" for="cobConta"><span>Conta</span><select id="cobConta"></select></label>
        <label class="campo" for="cobPlano"><span>Plano</span><select id="cobPlano"></select></label>
        <label class="campo" for="cobCiclo"><span>Ciclo</span><select id="cobCiclo"><option value="mensal">Mensal</option><option value="anual">Anual</option></select></label>
        <label class="campo" for="cobVencimento"><span>Primeiro vencimento</span><input id="cobVencimento" type="date"></label>
        <label class="campo" for="cobCpf"><span>CPF ou CNPJ (só vai para o Asaas, não fica gravado aqui)</span><input id="cobCpf" type="text" inputmode="numeric" autocomplete="off"></label>
        <button class="botao botao-principal" type="submit">Criar assinatura no Asaas</button>
      </form>
      <p id="linkNovo" class="aviso" hidden></p>
      <div class="rolar"><table class="tabela"><thead><tr><th>Conta</th><th>Status</th><th>Assinatura</th><th>Próximo vencimento</th><th>Histórico</th><th></th></tr></thead><tbody id="cobrancas"></tbody></table></div>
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
