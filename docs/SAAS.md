# Broquel como serviço (SaaS)

A camada SaaS fica ao lado do cofre. Nenhuma tabela antiga mudou, o formato do cofre e o cabeçalho de 357 bytes ficaram iguais, e a conta nunca abre o cofre.

## O que existe

| Parte | Onde | O que faz |
| --- | --- | --- |
| Cadastro controlado | `POST /v1/cofre` + `BROQUEL_CADASTRO` | `convite` (padrão): só cria cofre com código de convite. `aberto`: qualquer um, no plano `BROQUEL_PLANO_ABERTO`. `fechado`: ninguém. `BROQUEL_MAX_COFRES` limita o total (0 = sem limite). |
| Convites | `php artisan broquel:convite` | Gera um código de uso único (ou `--usos=N`), com plano e validade. O código vai no corpo (`"convite"`) ou no cabeçalho `X-Broquel-Convite`. |
| Planos e limites | tabelas `planos` e `cofre_planos` | Itens, espaço (bytes cifrados) e aparelhos. Cofre sem linha em `cofre_planos` (os que já existiam) fica no plano `ilimitado`. |
| Uso | `GET /v1/plano` (token do cofre) | Plano, validade, somente leitura e uso atual, para o app mostrar "x de y". |
| Contas | `/v1/conta/*` e página `/conta` | Login por link mágico no e-mail. Guarda e-mail, aceite dos termos e cofres ligados. |
| Ligar cofre à conta | `POST /v1/cofre/conta` (token do cofre) | Manda o link para o e-mail e devolve um código de 6 números, que só aparece no cofre aberto. A página do link pede esse código antes de ligar (5 erros queimam o link). Quem recebe o e-mail por engano não liga o cofre. |
| Exclusão | `DELETE /v1/conta` + `broquel:excluir-contas` | Agenda para 7 dias; o agendador apaga conta, cofres, itens, sessões e fatores. Dá para desistir antes. |
| Cobrança | `POST /v1/cobranca/webhook` | Eventos assinados com HMAC. Pagamento confirmado define plano e validade. Vencido além da carência (`BROQUEL_CARENCIA_DIAS`, padrão 7) vira somente leitura. Nada é apagado por falta de pagamento. |
| Textos legais | `/termos` e `/privacidade` | Rascunho com base na LGPD. Revise com um advogado antes de cobrar. |

## Respostas novas que os apps precisam tratar

- `403 convite_necessario` / `convite_invalido` / `cadastro_fechado` ao criar cofre.
- `403 limite_excedido` ao gravar item novo acima do plano. Editar e apagar continua liberado.
- `403 somente_leitura` ao gravar com o plano vencido ou o cofre bloqueado. Ler e exportar continua liberado.
- `403 limite_aparelhos` ao entrar de um aparelho novo acima do plano. Aparelho já usado nos últimos 30 dias sempre entra.

## Painel /admin

A entrada normal é em `/admin`: usuário (ou e-mail), senha e código TOTP. A senha fica em Argon2id. O segredo TOTP fica cifrado com a `APP_KEY`, no mesmo esquema do segundo fator dos cofres, e não abre nenhum cofre. O painel continua vendo só contagens, planos e e-mails de conta.

Cinco erros seguidos, de senha ou de código, bloqueiam aquele endereço e aquele usuário por 15 minutos. A mensagem de senha errada é a mesma se o usuário não existir. A sessão dura 30 minutos, num cookie `HttpOnly` e `SameSite=Strict` (e `Secure` em HTTPS). Os pedidos que mudam algo exigem o token CSRF que a própria página entrega. A auditoria registra `admin.entrou` e `admin.falha`, sem senha e sem blob.

Para criar ou trocar a credencial, no servidor, dentro de `servidor/`:

```sh
php artisan broquel:admin-credencial dono@exemplo.com
```

O comando pede a senha duas vezes, mostra o segredo TOTP (32 caracteres, 160 bits) e a URI `otpauth` uma vez, e só grava depois de um código válido. Segredos antigos, maiores, continuam sendo aceitos. Se perder o celular do autenticador, rode o comando de novo.

O link de recuperação continua: `php artisan broquel:admin` mostra `https://.../admin#t=...`, válido por 10 minutos e uma vez só. No painel dá para ver cofres, contas, uso e planos, criar e editar planos, gerar e encerrar convites, mudar plano e validade, pôr um cofre em somente leitura e cuidar da cobrança no Asaas.

## Planos

Cada plano tem identificador, nome, preço mensal, preço anual (opcional), limites de itens, bytes e aparelhos, e se é público. Vazio no limite significa ilimitado. Plano em uso (cofre, convite ou assinatura) não é apagado: só desativado. `ilimitado`, `gratis` e `completo` não são apagados. Desativar não tira o plano de quem já está nele.

## Asaas

O Broquel cria o cliente e a assinatura na API v3. A forma de pagamento é `UNDEFINED`: a pessoa escolhe PIX, boleto ou cartão na fatura do Asaas. Nenhum dado de cartão passa pelo Broquel. Sem `ASAAS_API_KEY`, o painel avisa e o resto continua funcionando.

Pagamento confirmado (`PAYMENT_RECEIVED` ou `PAYMENT_CONFIRMED`) define o plano e a validade até o próximo ciclo. Atraso (`PAYMENT_OVERDUE`) não apaga nada: depois de `BROQUEL_CARENCIA_DIAS` o cofre fica somente leitura. Cancelar a assinatura também não corta na hora. O mesmo `id` de evento do Asaas só vale uma vez. `PAYMENT_CONFIRMED` e `PAYMENT_RECEIVED` do mesmo pagamento não somam dois períodos.

### Onde pegar a chave

1. Entre em [https://www.asaas.com](https://www.asaas.com) (produção) ou [https://sandbox.asaas.com](https://sandbox.asaas.com) (testes).
2. Menu do usuário, Integrações, API. Gere uma chave de API. Ela começa com `$`.
3. No `.env` do servidor:

```
ASAAS_API_KEY=$aact_...
ASAAS_AMBIENTE=sandbox
ASAAS_WEBHOOK_TOKEN=um-token-seu-com-pelo-menos-32-caracteres
```

`ASAAS_AMBIENTE=producao` aponta para `https://api.asaas.com/v3`. Qualquer outro valor, inclusive `sandbox`, usa `https://api-sandbox.asaas.com/v3`. O token do webhook é seu, não a chave da API, e não pode ter espaço.

Depois: `php artisan config:cache`.

### Webhook no painel do Asaas

1. Integrações, Webhooks, novo webhook.
2. URL: `https://broquel.jracing.dev.br/v1/cobranca/asaas`
3. Token de autenticação: o mesmo valor de `ASAAS_WEBHOOK_TOKEN`. O Asaas manda esse valor no cabeçalho `asaas-access-token`.
4. Versão da API: 3. Envio: sequencial.
5. Marque estes eventos:
   - Cobranças: `PAYMENT_CREATED`, `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`, `PAYMENT_OVERDUE`, `PAYMENT_REFUNDED`, `PAYMENT_DELETED`
   - Assinaturas: `SUBSCRIPTION_INACTIVATED`, `SUBSCRIPTION_DELETED`
6. Se `BROQUEL_IPS` estiver preenchido, inclua os IPs de saída do Asaas, senão o webhook é recusado antes do token.

No painel do Broquel, em Cobranças, escolha a conta, o plano e o ciclo e crie a assinatura. O link que aparecer é a fatura do Asaas. "Reenviar link" busca de novo essa URL (o Asaas não tem um reenvio de e-mail separado para cobrança de assinatura). Cancelar chama `DELETE /v3/subscriptions/{id}`.

## Administração (no servidor)

```sh
php artisan broquel:admin-credencial dono@exemplo.com   # usuário, senha e TOTP do painel
php artisan broquel:admin                                 # link de recuperação, 10 minutos, uma vez
php artisan broquel:convite --plano=completo --usos=1 --dias=30 --obs="amigo"
php artisan broquel:planos
php artisan broquel:cofres
php artisan broquel:plano <cofre_id> completo --ate=2027-12-31
php artisan broquel:bloquear <cofre_id>            # somente leitura
php artisan broquel:bloquear <cofre_id> --desbloquear
php artisan broquel:excluir-contas
php artisan broquel:limpar                         # apaga desafios, links e sessões vencidos
php artisan broquel:testar-email voce@exemplo.com  # confere o SMTP
```

`broquel:excluir-contas` (de hora em hora) e `broquel:limpar` (uma vez por dia) rodam sozinhos pelo agendador do Laravel. Para isso o servidor precisa de um Cron que chame `php artisan schedule:run` a cada minuto (veja [IMPLANTACAO.md](IMPLANTACAO.md)).

Os planos são linhas da tabela `planos` (`ilimitado`, `gratis` e `completo` já vêm criados). Para mudar limites, edite a linha.

## Webhook de cobrança

O corpo é JSON neutro, assinado com `hex(HMAC-SHA256(corpo, BROQUEL_COBRANCA_SEGREDO))` no cabeçalho `X-Broquel-Assinatura`:

```json
{"evento_id": "pg_123", "tipo": "pagamento_confirmado", "conta_id": "<uuid>", "plano_id": "completo", "valido_ate": "2027-01-20T00:00:00Z"}
```

Tipos: `pagamento_confirmado`, `pagamento_atrasado`, `assinatura_cancelada`. O mesmo `evento_id` só vale uma vez. Com o segredo vazio a rota responde 404. O gateway escolhido (Asaas, Mercado Pago ou Stripe) entra com um adaptador pequeno que traduz o evento dele para este formato. Se `BROQUEL_IPS` estiver preenchido, inclua os IPs do gateway.

## Variáveis novas do `.env`

```
BROQUEL_CADASTRO=convite
BROQUEL_MAX_COFRES=0
BROQUEL_PLANO_SEM_REGISTRO=ilimitado
BROQUEL_PLANO_ABERTO=gratis
BROQUEL_CARENCIA_DIAS=7
BROQUEL_TERMOS_VERSAO=2026-11-20
BROQUEL_RESPONSAVEL=jracing.dev.br
BROQUEL_CONTATO=privacidade@jracing.dev.br
BROQUEL_COBRANCA_SEGREDO=
```

O link mágico usa `APP_URL` e o e-mail configurado em `MAIL_*`. Sem SMTP configurado (`MAIL_MAILER=log`), o link vai para o log. Como ligar o SMTP: [EMAIL.md](EMAIL.md).

## Ainda falta

- Revisão jurídica dos termos e da política, e CNPJ do responsável.
