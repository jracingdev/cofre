// Painel /admin. A sessão é um cookie seguro desta aba e vale 30 minutos.
(function () {
  'use strict';
  var el = function (id) { return document.getElementById(id); };
  var planos = [];

  function aviso(texto, tipo) {
    var c = el('mensagem');
    c.className = texto ? (tipo === 'erro' ? 'erro' : 'aviso') : '';
    c.textContent = texto || '';
  }
  function csrf() {
    var partes = document.cookie ? document.cookie.split('; ') : [];
    for (var i = 0; i < partes.length; i++) {
      if (partes[i].indexOf('broquel_admin_csrf=') === 0) {
        return decodeURIComponent(partes[i].slice('broquel_admin_csrf='.length));
      }
    }
    return '';
  }

  function api(metodo, caminho, corpo) {
    var h = { 'Accept': 'application/json', 'X-Broquel-Admin-Csrf': csrf() };
    if (corpo) { h['Content-Type'] = 'application/json'; }
    return fetch('/v1' + caminho, { method: metodo, headers: h, body: corpo ? JSON.stringify(corpo) : undefined, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok) { var e = new Error(d.mensagem || 'Não foi possível concluir.'); e.status = r.status; throw e; }
          return d;
        });
      });
  }

  function tamanho(b) { return b >= 1e6 ? (b / 1e6).toFixed(1).replace('.', ',') + ' MB' : Math.round(b / 1e3) + ' KB'; }
  function data(iso) { return iso ? new Date(iso).toLocaleDateString('pt-BR') : '-'; }
  function celula(tr, texto) { var td = document.createElement('td'); td.textContent = texto; tr.appendChild(td); return td; }
  function botao(texto, acao) { var b = document.createElement('button'); b.type = 'button'; b.textContent = texto; b.addEventListener('click', acao); return b; }
  function seletorPlanos(atual) {
    var s = document.createElement('select');
    planos.forEach(function (p) { var o = document.createElement('option'); o.value = p.id; o.textContent = p.nome; if (p.id === atual) { o.selected = true; } s.appendChild(o); });
    return s;
  }

  function sair401(e) { if (e.status === 401) { mostrarFora(); return; } aviso(e.message, 'erro'); }
  function mostrarFora() {
    el('fora').hidden = false;
    el('painel').hidden = true;
    var usuario = el('usuario');
    if (usuario) { usuario.focus(); }
  }

  function carregar() {
    return api('GET', '/admin/resumo').then(function (r) {
      planos = r.planos;
      el('resumo').textContent = 'Cadastro: ' + r.cadastro + ' · ' + r.cofres + ' cofres · ' + r.contas + ' contas · '
        + r.convites_ativos + ' convites ativos · ' + r.exclusoes_agendadas + ' exclusões agendadas';
      var sel = el('convPlano'); sel.textContent = '';
      planos.forEach(function (p) {
        if (p.ativo === false) { return; }
        var o = document.createElement('option'); o.value = p.id; o.textContent = p.nome; if (p.id === 'completo') { o.selected = true; } sel.appendChild(o);
      });
      el('fora').hidden = true; el('painel').hidden = false;
      return Promise.all([api('GET', '/admin/convites'), api('GET', '/admin/cofres'), api('GET', '/admin/planos'), api('GET', '/admin/cobrancas')]);
    }).then(function (res) {
      if (!res) { return; }
      var tc = el('convites'); tc.textContent = '';
      res[0].convites.forEach(function (c) {
        var tr = document.createElement('tr');
        celula(tr, c.plano_id); celula(tr, c.usos + ' de ' + c.usos_max); celula(tr, data(c.expira_em)); celula(tr, c.observacao || '');
        var td = celula(tr, '');
        if (c.usos < c.usos_max) {
          td.appendChild(botao('Encerrar', function () { api('DELETE', '/admin/convites/' + c.id).then(carregar).catch(sair401); }));
        }
        tc.appendChild(tr);
      });
      var tb = el('cofres'); tb.textContent = '';
      res[1].cofres.forEach(function (c) {
        var tr = document.createElement('tr');
        celula(tr, c.cofre_id.slice(0, 12) + '…').title = c.cofre_id;
        celula(tr, c.email || '-');
        var tdPlano = celula(tr, ''); var sel = seletorPlanos(c.situacao.plano.id); tdPlano.appendChild(sel);
        celula(tr, c.uso.itens + ' itens · ' + tamanho(c.uso.bytes) + ' · ' + c.uso.aparelhos + ' aparelhos');
        var tdAte = celula(tr, ''); var ate = document.createElement('input'); ate.type = 'date';
        if (c.situacao.valido_ate) { ate.value = c.situacao.valido_ate.slice(0, 10); }
        tdAte.appendChild(ate);
        var tdAcoes = celula(tr, '');
        tdAcoes.appendChild(botao('Salvar plano', function () {
          api('PUT', '/admin/cofres/' + c.cofre_id + '/plano', { plano_id: sel.value, valido_ate: ate.value || null })
            .then(function () { aviso('Plano salvo.'); return carregar(); }).catch(sair401);
        }));
        tdAcoes.appendChild(document.createTextNode(' '));
        tdAcoes.appendChild(botao(c.situacao.bloqueado ? 'Desbloquear' : 'Só leitura', function () {
          api('PUT', '/admin/cofres/' + c.cofre_id + '/bloqueio', { bloquear: !c.situacao.bloqueado })
            .then(carregar).catch(sair401);
        }));
        if (c.situacao.somente_leitura) { tdAcoes.appendChild(document.createTextNode(' · somente leitura')); }
        tb.appendChild(tr);
      });
      desenharPlanos(res[2].planos);
      desenharCobrancas(res[3]);
    }).catch(sair401);
  }

  function reais(centavos) {
    if (centavos === null || centavos === undefined) { return '—'; }
    return 'R$ ' + (centavos / 100).toFixed(2).replace('.', ',');
  }
  function limite(valor) { return valor === null || valor === undefined ? 'ilimitado' : String(valor); }
  function preencherPlano(p) {
    el('planoId').value = p ? p.id : '';
    el('planoId').readOnly = !!p;
    el('planoNome').value = p ? p.nome : '';
    el('planoMensal').value = p ? (p.preco_centavos / 100).toFixed(2).replace('.', ',') : '0';
    el('planoAnual').value = p && p.preco_anual_centavos !== null ? (p.preco_anual_centavos / 100).toFixed(2).replace('.', ',') : '';
    el('planoItens').value = p && p.max_itens !== null ? p.max_itens : '';
    el('planoBytes').value = p && p.max_bytes !== null ? p.max_bytes : '';
    el('planoAparelhos').value = p && p.max_aparelhos !== null ? p.max_aparelhos : '';
    el('planoPublico').checked = p ? !!p.publico : false;
    el('planoAtivo').checked = p ? !!p.ativo : true;
  }
  function corpoPlano() {
    return {
      id: el('planoId').value.trim(),
      nome: el('planoNome').value.trim(),
      preco_mensal: el('planoMensal').value.trim(),
      preco_anual: el('planoAnual').value.trim(),
      max_itens: el('planoItens').value,
      max_bytes: el('planoBytes').value,
      max_aparelhos: el('planoAparelhos').value,
      publico: el('planoPublico').checked,
      ativo: el('planoAtivo').checked
    };
  }
  function desenharPlanos(lista) {
    var tb = el('planos'); tb.textContent = '';
    lista.forEach(function (p) {
      var tr = document.createElement('tr');
      celula(tr, p.nome + ' (' + p.id + ')');
      celula(tr, reais(p.preco_centavos) + ' / mês · ' + reais(p.preco_anual_centavos) + ' / ano');
      celula(tr, limite(p.max_itens) + ' itens · ' + limite(p.max_bytes) + ' bytes · ' + limite(p.max_aparelhos) + ' aparelhos');
      celula(tr, p.publico ? 'sim' : 'não');
      celula(tr, p.ativo ? 'sim' : 'não');
      var td = celula(tr, '');
      td.appendChild(botao('Editar', function () { preencherPlano(p); el('planoNome').focus(); }));
      td.appendChild(document.createTextNode(' '));
      if (p.ativo) {
        td.appendChild(botao('Desativar', function () {
          api('POST', '/admin/planos/' + encodeURIComponent(p.id) + '/desativar').then(function () { aviso('Plano desativado.'); return carregar(); }).catch(sair401);
        }));
        td.appendChild(document.createTextNode(' '));
      }
      td.appendChild(botao('Apagar', function () {
        api('DELETE', '/admin/planos/' + encodeURIComponent(p.id)).then(function () { aviso('Plano apagado.'); preencherPlano(null); return carregar(); }).catch(sair401);
      }));
      tb.appendChild(tr);
    });
  }
  var rotuloStatus = { sem_assinatura: 'sem assinatura', em_dia: 'em dia', vencido: 'vencido', carencia: 'em carência', somente_leitura: 'somente leitura' };
  function desenharCobrancas(dados) {
    el('asaasAviso').hidden = !!dados.asaas;
    var contas = dados.contas || [];
    var selConta = el('cobConta'); var selPlano = el('cobPlano');
    var contaAtual = selConta.value; var planoAtual = selPlano.value;
    selConta.textContent = ''; selPlano.textContent = '';
    contas.forEach(function (c) {
      var o = document.createElement('option'); o.value = c.conta_id; o.textContent = c.email; selConta.appendChild(o);
    });
    if (contaAtual) { selConta.value = contaAtual; }
    planos.forEach(function (p) {
      if (p.ativo === false) { return; }
      var o = document.createElement('option'); o.value = p.id; o.textContent = p.nome; selPlano.appendChild(o);
    });
    if (planoAtual) { selPlano.value = planoAtual; }
    var tb = el('cobrancas'); tb.textContent = '';
    contas.forEach(function (c) {
      var tr = document.createElement('tr');
      celula(tr, c.email);
      celula(tr, rotuloStatus[c.status] || c.status);
      celula(tr, c.assinatura ? c.assinatura.plano_id + ' · ' + c.assinatura.ciclo + ' · ' + c.assinatura.status : '—');
      celula(tr, c.assinatura ? data(c.assinatura.proximo_vencimento) : '—');
      var historico = (c.pagamentos || []).map(function (p) {
        return reais(p.valor_centavos) + ' ' + p.status + (p.vencimento ? ' vence ' + p.vencimento : '');
      }).join('; ');
      celula(tr, historico || '—');
      var td = celula(tr, '');
      if (c.assinatura && c.assinatura.status === 'ativa') {
        td.appendChild(botao('Cancelar', function () {
          api('POST', '/admin/cobrancas/' + c.assinatura.id + '/cancelar').then(function () { aviso('Assinatura cancelada. O cofre segue até o fim da validade.'); return carregar(); }).catch(sair401);
        }));
        td.appendChild(document.createTextNode(' '));
        td.appendChild(botao('Reenviar link', function () {
          api('POST', '/admin/cobrancas/' + c.assinatura.id + '/link').then(function (r) {
            var p = el('linkNovo'); p.hidden = false; p.textContent = 'Link de pagamento: ' + r.link;
            return carregar();
          }).catch(sair401);
        }));
      }
      if (c.assinatura && typeof c.assinatura.link === 'string' && c.assinatura.link.indexOf('https://') === 0) {
        td.appendChild(document.createTextNode(' '));
        var a = document.createElement('a'); a.href = c.assinatura.link; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = 'Abrir link';
        td.appendChild(a);
      }
      tb.appendChild(tr);
    });
  }

  el('criarConvite').addEventListener('click', function () {
    api('POST', '/admin/convites', {
      plano_id: el('convPlano').value, usos: Number(el('convUsos').value), dias: Number(el('convDias').value), observacao: el('convObs').value.trim()
    }).then(function (r) {
      var p = el('codigoNovo'); p.hidden = false;
      p.textContent = 'Convite: ' + r.codigo + ' (copie agora, ele não aparece de novo)';
      return carregar();
    }).catch(sair401);
  });
  el('atualizar').addEventListener('click', function () { aviso(''); carregar(); });
  el('sair').addEventListener('click', function () {
    api('POST', '/admin/sair').catch(function () {}).then(function () { mostrarFora(); });
  });
  el('formPlano').addEventListener('submit', function (evento) {
    evento.preventDefault();
    var editando = el('planoId').readOnly;
    var caminho = editando ? '/admin/planos/' + encodeURIComponent(el('planoId').value.trim()) : '/admin/planos';
    api(editando ? 'PUT' : 'POST', caminho, corpoPlano()).then(function () {
      aviso('Plano salvo.');
      preencherPlano(null);
      return carregar();
    }).catch(sair401);
  });
  el('limparPlano').addEventListener('click', function () { preencherPlano(null); el('planoId').focus(); });
  el('formCobranca').addEventListener('submit', function (evento) {
    evento.preventDefault();
    api('POST', '/admin/cobrancas', {
      conta_id: el('cobConta').value,
      plano_id: el('cobPlano').value,
      ciclo: el('cobCiclo').value,
      vencimento: el('cobVencimento').value,
      cpf: el('cobCpf').value.trim()
    }).then(function (r) {
      el('cobCpf').value = '';
      var p = el('linkNovo');
      p.hidden = !r.link;
      p.textContent = r.link ? 'Link de pagamento: ' + r.link : '';
      aviso(r.link ? 'Assinatura criada.' : 'Assinatura criada. O link ainda não saiu; use Reenviar link daqui a pouco.');
      return carregar();
    }).catch(sair401);
  });
  el('formEntrar').addEventListener('submit', function (evento) {
    evento.preventDefault();
    aviso('');
    api('POST', '/admin/entrar', {
      usuario: el('usuario').value,
      senha: el('senha').value,
      codigo: el('codigo').value.trim()
    }).then(function () {
      el('senha').value = '';
      el('codigo').value = '';
      return carregar();
    }).catch(function (e) {
      aviso(e.message, 'erro');
      if (e.status === 401 && /[Cc]ódigo/.test(e.message)) { el('codigo').focus(); }
      else { el('usuario').focus(); }
    });
  });

  var hash = window.location.hash;
  if (hash.indexOf('#t=') === 0) {
    var t = hash.slice(3);
    history.replaceState(null, '', window.location.pathname);
    api('POST', '/admin/entrar', { token: t }).then(function () { return carregar(); }).catch(function (e) { aviso(e.message, 'erro'); mostrarFora(); });
  } else {
    carregar().catch(function () { mostrarFora(); });
  }
})();
