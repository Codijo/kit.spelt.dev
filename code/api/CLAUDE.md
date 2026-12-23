# CLAUDE.md — starter-kit / API

Guia de contexto para o Claude Code neste ambiente. Leia antes de qualquer tarefa.

---

## O que é

**API** de um novo produto SaaS já plugado ao **Spelt** (Starter Kit). Enxuta por
design (*bridge leve*): traz só a casca Laravel, as convenções e a **camada de
integração com o Spelt**. O comercial — billing, planos, cobrança, fatura, suporte,
notificações — **fica no Spelt**; este projeto é **cliente** da External API v1 do
Spelt e **recebe webhooks** dele.

> Spec canônica: `docs/technical/starter-kit.md` no repositório do kit (`Codijo/kit.spelt.dev`). O projeto gerado
> pelo scaffold não recebe a pasta `docs/` do kit: consulte lá.
> Briefs de produtos de referência + o TEMPLATE de brief: `docs/starter-kit-ideas/`.

## Ambiente

Roda **exclusivamente em Docker**. **Nunca execute na máquina hospedeira** `composer`,
`artisan`, `npm`, `php` — só **dentro do container**.

**Container de DEV** (existe só em desenvolvimento, **nunca em produção**):
- Container: `kit-php-api` · contexto Docker: `vm-docker-code`
- Caminho da app no container: `/var/www/html/api.spelt.dev`
- Padrão de execução (agente tem acesso a este container de teste):
  ```bash
  docker --context vm-docker-code exec -w /var/www/html/api.spelt.dev kit-php-api <cmd>
  # ex.: ... php artisan migrate   |   ... php artisan test
  ```
- **A suíte roda no MySQL**, nunca no SQLite: `tests/bootstrap.php` deriva o banco de teste do `DB_DATABASE` do
  `.env` (`<app>_testing`) e o cria se faltar, então o usuário do `.env` precisa de `CREATE` no servidor. O SQLite
  aceitava migration que o MySQL recusa, e vice-versa.
- 🔴 **Agente testa sempre na própria lane: `-e TEST_LANE=auto`**, inclusive no `--filter` de um arquivo só. Sem
  lane, a execução cai no `<app>_testing`, disputado por todas as sessões, e o `migrate:fresh` de uma derruba a
  outra. O `auto` sorteia uma lane livre do pool (`b`, `c`, `d`) com banco próprio (`<app>_<lane>_testing`),
  criado na hora e apagado no fim — Ctrl+C incluído; o que escapa (`kill -9`) é coletado pela execução seguinte.
  Pool cheio = espere. Conexão extra que aponte para banco real fica desligada no `phpunit.xml` (`unreachable_*`
  com `force="true"`). Peças: `Tests\Support\TestLane` e
  `Tests\Support\TestingDatabaseGuard` (toda conexão em `_testing`, `:memory:` ou `unreachable_*`), ligadas no
  `createApplication()` do `TestCase`; catracas em `tests/{Unit,Feature}/Support/`. O código das duas classes é o
  mesmo em todo projeto que as usa — ao atualizar, compare `php -w <arquivo> | md5sum` entre as cópias.

> O Platform terá o seu próprio container de DEV (a ser criado quando aquela fase chegar).

### Boot do container — `init-laravel.sh`

Convenção comum a todos os projetos do kit: um `init-laravel.sh` na raiz de cada app,
rodado pelo `command:` do compose a cada subida. **Idempotente** — cria storage dirs, ajusta
permissões (775), copia `.env` do `.env.example` se faltar, `composer install`, `key:generate`
se sem `APP_KEY`, limpa caches, `storage:link` e `npm install` (só se houver `package.json`).
É o **mesmo arquivo** na API e no Platform.

```yaml
# API:      command: sh -c "chown 1000:1000 <app> -R && cd <app> && ./init-laravel.sh && tail -f /dev/null"
# Platform: command: sh -c "chown 1000:1000 <app> -R && cd <app> && ./init-laravel.sh && npm run dev -- --host 0.0.0.0"
```

> **Não roda `migrate`** (evita a armadilha "migrate a cada boot" do deploy). Rode uma vez
> após o primeiro boot: `php artisan migrate`.

---

## Stack
- Laravel 12 / PHP 8.2 · MySQL · Redis (cache/fila/sessão)
- Auth: **Laravel Sanctum**, guard único `api`. **SSO-only** — os usuários nascem do
  handoff do Spelt; o kit **não gere senha** (ver spec §12).

## Convenção de namespaces — **o Model manda o domínio**

Namespaces "ricos" que explicam a função, no padrão do Spelt. **O Model define o
domínio; Controllers, Services, Requests, Jobs e traits seguem a MESMA cadência.**

| Domínio | Model | Onde vivem os companheiros |
|---|---|---|
| `Core\Account` | `Models\Core\Account\{Account,User,PersonalAccessToken}` | `Services\Core\Account\*`, `Http\Controllers\Core\Account\*`, `Traits\Core\Account\*` |
| `Billing` | `Models\Billing\{Subscription,CreditLedger}` | `Services\Billing\*` (CreditService, EntitlementService…), `Http\Controllers\Billing\*` |
| `Spelt` (integração) | `Models\Spelt\WebhookEvent` | `Services\Spelt\*` (SpeltClient, WebhookProcessor, AccountService…), `Http\Controllers\Spelt\*` |

- **Tabelas prefixadas por domínio**: `core_accounts`, `core_account_users`,
  `billing_subscriptions`, `billing_credit_ledger`, `spelt_webhook_events`.
- **Rotas** em `routes/api/{Domínio}/{Model}Route.php` (auto-carregadas pelo
  `RouteServiceProvider`, grupo `api` + prefixo `/api`); fallback em `routes/api/Api.php`.
  Cada arquivo declara só o middleware adicional (`auth:api`, `spelt.webhook`, …).
- **Migrations** em `database/migrations/{Domínio}/…` (loader recursivo no `AppServiceProvider`).
- **Contratos**: `App\Contracts\*`. O produto implementa o `ProductProvisioner`; o
  `Storage\BucketInterface` já vem implementado (seção "Storage de objetos").
- Ao criar QUALQUER classe nova, primeiro decida o domínio do Model; o resto segue.

## Tenancy leve — `account_id` é o `tenant_id` daqui

`Account` = um **Tenant (customer) do Spelt espelhado** (`spelt_tenant_id`). Todo dado
do produto pertence a uma Account; o isolamento é por `account_id`.

- Leitura: `Models\...\Scope::forCurrentAccount()` em **TODA** query de dado do produto.
- Escrita: `Traits\Core\Account\Authorization::injectAccountId()` / `ensureAccountOwnership()`.
- Esquecer o scope é o mesmo vetor de vazamento entre contas que esquecer o `tenant_id`
  no Spelt.

## Camada de integração com o Spelt (o núcleo)

> **O Spelt é a fonte da verdade de tudo o que é administrativo**: assinatura, acesso, tolerância de atraso, pausa,
> cancelamento, plano, entitlements e saldo de crédito. O produto **lê o veredito do Spelt e não recalcula** com
> regra própria. O espelho local (`Billing\Subscription`, ledger) é cache e reserva, nunca segunda opinião. O gate
> é o `has_access` do Spelt, sozinho, e o saldo é o `net_available` dele. Se faltar um dado, o conserto é no Spelt.

- **`Services\Spelt\SpeltClient`** — cliente da External API v1 (getPlan, getSubscription,
  generateReverseSso…) e das rotas de crédito da Partner API (`creditBalance`, `consumeCredit`). *(Bloco 2)*
- **Webhook receiver** — `POST /api/spelt/webhook`, valida o Bearer secret, idempotente
  por `spelt_event_id` (`Models\Spelt\WebhookEvent`), enfileira. *(Bloco 2)*
- **`Models\Billing\Subscription`** — espelho do estado de billing + snapshot de
  **entitlements** (`entitlement()`, `allows()`, `withinLimit()` na `Account`). Spec §9. O snapshot é o plano
  sobreposto pelo que o Seller customizou para a assinatura ("Features & Limites" no Spelt: `features[]` com
  `source = subscription_override` no webhook e no `GET /customer/{id}/subscription`), `EntitlementService::refresh()`.
  Corrigido em 2026-11-11: até então só o plano valia (`SubscriptionOverridesTest`).
- **`Services\Spelt\SubscriptionSync`** — caminho único para refletir a assinatura (SSO, webhook, fatura paga e
  reconcile). Regras que moram nele, e não em quem chama:
  - **Qual assinatura vale** (`pick()`): a viva mais cara; empate, a mais nova. Webhook de OUTRA assinatura, morta
    ou mais barata, não sobrescreve a viva do espelho (plano gratuito em paralelo, rebaixamento por inadimplência).
  - **Payload parcial** (o do SSO, sem `features` nem preço) não apaga o que o completo trouxe da mesma assinatura.
  - **`cancelled_at`** é gravado uma vez, quando o cancelamento valeu (`ends_at` do Spelt), e zera na reativação.
    É a referência para qualquer prazo contado a partir do cancelamento.
  - **`seller.invoice.paid` não decide acesso**: relê a assinatura no Spelt. Fatura paga de avulso ou de conta
    cancelada não religa nada.
- **Sessões caem quando a conta é suspensa ou cancelada** (`seller.customer.suspended|cancelled` →
  `AccountService::revokeSessions()`). O gate fecha as rotas do produto pelo `has_access`; a revogação fecha o que
  fica fora dele (`/me`, portal). Quem volta a ter acesso entra de novo pelo SSO.
- **Membros e papéis** (2026-12-04) — usuário é pessoa: o membro da conta no portal do Spelt, com o papel de lá.
  Entra pelo `user` do SSO, pelos webhooks `seller.customer.user.created|updated|removed` e pelo
  `spelt:members:reconcile` (de hora em hora, `GET /customer/{id}/user`), todos pelo `Services\Core\Account\MemberSync`.
  O kit espelha; convite, papel e remoção são feitos na tela Membros do portal.
  - Membro removido ou fora de `active`: usuário inativo e tokens apagados na hora. Inativo não entra pelo SSO (403);
    `user` de outro customer no payload é recusado (401).
  - Webhook de conta, assinatura e crédito não cria usuário (o e-mail deles é o da conta). O usuário antigo com o
    e-mail da conta é adotado pelo membro de mesmo e-mail; sem ele, o reconcile o desativa. SSO sem `user` segue com
    o usuário da conta.
  - **Papel:** `Enums\Type\Core\UserRole`, espelho do Spelt. O kit só separa quem administra a conta
    (`managesAccount()`, hoje o Admin) de quem opera; papel desconhecido ou nulo opera. O middleware `account.admin`
    guarda o `portal-link`; rota do produto que configure a conta ou gaste entra nele. O `/me` e o SSO levam
    `user.role` e `user.is_admin`.
  - **Sessão de suporte** ("Entrar como cliente" no Spelt, bloco `impersonation` do SSO): o kit não abre, só registra.
    Entra com o papel do membro; o token (`spelt-support`) guarda quem do Seller está ali (`impersonator_*`), o `/me`
    devolve `impersonation` e o `last_login_at` do membro não muda.
  - O factory cria Admin; teste de quem opera usa `User::factory()->role(UserRole::MARKETING)`. Ver `MemberTest`.
- **SSO: só 404 é "token inválido".** Chave recusada, 5xx ou rede lançam `SpeltUnavailableException` e o endpoint
  responde 503, com o motivo no log. Não trate falha do Spelt como token vencido.
- **Crédito — o saldo é do Spelt** (módulo de Créditos). Spec §8.6.
  - **Saldo:** `CreditService::balance()` = `net_available` do Spelt (Partner API, cache de 5 min) menos o consumo
    ainda não enviado. Sem resposta do Spelt (fora do ar, conta do `dev:token`), cai no ledger local.
  - **Pode consumir?** `CreditService::canConsume()` = o `can_consume` do Spelt. **Não decida pelo sinal do
    saldo**: em plano com excedente pós-pago, saldo negativo é normal e vai para a fatura, até o `credit_limit`.
    O `balance()` é o número a mostrar; o `canConsume()` é a pergunta antes de uma operação que consome.
    Trava local só no pré-pago: sem excedente no plano, o consumo ainda não enviado ao Spelt conta contra o saldo.
  - **Consumo:** o produto grava no `Models\Billing\CreditLedger` (`CreditService::consume`) e o
    `spelt:credit:flush` (a cada 5 min, `Services\Spelt\CreditUsageReporter`) envia ao
    `POST /api/partner/v1/customer/{id}/credit/{slug}/consume`. A `spelt_report_reference` é gravada antes do
    envio: o retry manda a mesma referência e o Spelt responde como replay.
  - **Ledger:** fila do consumo, histórico e reserva. `credit.granted`/`credit.expired` gravam nele e apagam o cache
    do saldo. O `spelt:reconcile` avisa quando ele não fecha com o Spelt.
  - **Não use `usage-record`** (`reportUsage`) para crédito: é medição de cobrança por uso e não abate lote.
  - **Devolução de crédito** (2026-12-14, veio da Fábrica de Lead): `Services\Billing\CreditRefundService::request()`
    pede ao Spelt (`POST /seller/external/v1/credit/grant`, `SpeltClient::grantCredit()`) e o lote chega ao ledger
    pelo `credit.granted`. A política é do produto, em `config/credits.php › refunds`: cada motivo com o teto em % da
    franquia do plano (`spelt-catalog.plans.<slug>.credits`) por mês da franquia, contado da renovação (o anual
    também tem teto por mês). **No kit a lista vem vazia e não há env para ligar**: sem motivo, nada é devolvido.
    - A vaga é uma linha em `billing_credit_refunds` (`Models\Billing\CreditRefund`), criada sob trava por conta e
      única por `(account_id, reference)`. O `SendCreditRefundJob` envia (uma tentativa, não lança); se falhar, o
      `spelt:credit:flush` reenvia com a mesma `Idempotency-Key` (`credit-refund:{reference}`) e avisa o que passou
      de 1 h. Fica na eliminação da conta (`KEPT_TABLES`).
    - **A referência é do fato**: quem pede escolhe (na Fábrica, `lead:{id}:{entrega}`, para a reentrega cobrar e
      poder devolver de novo). O retorno (`CreditRefundOutcome`): `not_allowed`, `already`, `cap_reached`, `requested`.
    - Validade do lote: a do plano, senão a global do catálogo; sem um número de dias nas duas, a
      `credits.refund_expiry_days` (o `credit/grant` exige ≥ 1).
    - **Tela:** a rota da lista devolve `credit_refunds` (`CreditRefundService::allowances()`, `{enabled, cap, used,
      remaining, cycle_ends_at}` por motivo) para o Platform dizer o teto antes do clique; a ação que devolve
      responde o `status` do pedido e o `allowance` do motivo; o item expõe `pending`/`refunded` pelo `morphMany`
      do assunto (`CreditRefund::state()`). Ver `tests/Feature/CreditRefundTest.php`.
- **`App\Contracts\ProductProvisioner`** — ganchos `provision`/`onPlanChanged`/`teardown`
  (por fila). Padrão = `Services\Spelt\NullProductProvisioner` (no-op). Spec §10.

### Notificações do produto — o Spelt avisa o cliente, o kit grava o fato

O produto detecta um fato e chama `Services\Spelt\ProductNotifier::notify()`; o Spelt entrega o e-mail e o sino
(texto, remetente e descadastro ficam lá). Contrato e passo a passo:
`docs/technical/spelt-product-notifications.md`, no repositório do kit.

- **A `Idempotency-Key` é do FATO, nunca da tentativa.** No Spelt ela não expira: chave aleatória por tentativa faz de
  cada retry um segundo e-mail. Monte com `ProductNotifier::keyFor($event, $account, ...partes do fato)`.
- **Uma linha por fato** em `spelt_product_notifications` (`Models\Spelt\ProductNotification`), única pela chave. O
  mesmo fato detectado duas vezes grava e enfileira uma vez. Sai na eliminação de dados da conta.
- **`Jobs\Spelt\ProductNotificationJob`**: 6 tentativas com backoff. Repete transporte, `429` (depois do
  `Retry-After`), `5xx` e canal `enqueue_failed`; os outros `4xx` viram `refused` com o `code`, sem repetir.
- **`SpeltClient::sendNotification()`** devolve null com `code` e `retry_after` no `lastError()`, e não usa `retry()`:
  quem repete é a fila.
- **Aviso novo** = um `case` em `Enums\Type\Spelt\ProductNotificationEvent` (o valor é a chave criada no App do Spelt)
  + a chamada do `notify()`. O `USAGE_LIMIT_REACHED` é só o exemplo.
- **`SPELT_NOTIFICATIONS_ENABLED`** vem `false` e é lida só no worker: desligada, o fato é gravado (`disabled`) e o
  aviso não sai. Em DEV, ligue só com chave `splt_test_` (simula, não entrega). Fila: `QUEUE_SPELT_NOTIFICATION`.

### Comandos de dev — conta local vs. compra real no Spelt

| Comando | O que faz | Quando usar |
|---|---|---|
| `dev:token` | Cria conta+assinatura+créditos **só no produto** (local) e imprime um token. NÃO existe no Spelt. | Testar o Platform isolado, sem o Spelt. |
| `dev:spelt-purchase {plan_id?}` | Cria customer + usuário + assinatura no **Spelt** e **quita a fatura** (test mode) → ativa + concede os créditos do plano + dispara os webhooks. | Testar o **portal Customer do Spelt** de verdade (assinatura/créditos reais). |
| `spelt:catalog:sync` | Cria/confere no **Spelt** a categoria, o tipo de crédito, as features e os planos de `config/spelt-catalog.php`. Não é comando de dev: roda também em produção (seção abaixo). | Antes do `dev:spelt-purchase`, e sempre que a tabela de planos mudar. Substituiu o `dev:spelt-catalog` em 2026-12-04. |

`dev:spelt-purchase` exige `SPELT_API_URL` + `SPELT_API_KEY` (use `splt_test_`). Sem `plan_id`,
lista os planos e pergunta. A quitação é via `POST /invoice/{id}/pay` (Payment COMPLETED sem
dinheiro real). **Gotcha:** o `GET /invoice/{id}` da External API pode estar quebrado (relação
`items` inexistente no Spelt) — o comando cai no `total_price` da assinatura como valor da
quitação, então não depende dele.

### Catálogo de planos — `spelt:catalog:sync`

A tabela comercial (preço, franquia de créditos e validade, limites por feature, trial, anual, troca pelo
próprio cliente, legados) vive em **`config/spelt-catalog.php`**, que no kit traz um catálogo de exemplo.
Mudar plano = editar o config e:

```bash
php artisan spelt:catalog:sync --dry-run       # relatório: o que cria, o que diverge
php artisan spelt:catalog:sync                 # cria o que falta + alinha o estrutural
php artisan spelt:catalog:sync --sync-values   # também sobrescreve nome/preço/limite/franquia divergentes
```

- **É cliente da External API, não CRUD de catálogo** (spec §6.2): o cadastro de planos continua sendo a tela do
  Spelt. O comando só leva a tabela do config para lá, por slug, e relata a diferença. Não há tela nem rota de
  plano no kit.
- **Valor editado na tela do Spelt não é sobrescrito** sem `--sync-values`: aparece como "divergência (mantida)".
  Entra sempre o que é estrutural: status ativo, categoria do plano, `self_service`, vínculo e franquia ausentes,
  legados arquivados.
- **Só escreve quando algo difere.** Cada vínculo de feature gravado notifica o plano (`seller.plan.updated`); a
  segunda execução sem mudança não faz escrita nenhuma.
- **Listagem paginada:** `SpeltClient::listCatalog()` percorre todas as páginas. Ler só a primeira (20 itens) criava
  duplicata em Seller com catálogo grande.
- **Roda em produção**, com confirmação (`--force` pula). O alvo é o Spelt de `SPELT_API_URL` com a `SPELT_API_KEY`
  (`splt_test_` grava no modo de teste). 🔴 Confira os dois antes de rodar sem `--dry-run`.
- `PRODUCT_PLATFORM_URL` vira o `app_url` da categoria: vazio, o cliente assina e não tem link para entrar (o
  comando avisa). `PRODUCT_ICON_URL` é o ícone do card.
- Depende de `PUT plan-feature/{id}` e de `settings` no `GET /plan` da External API do Spelt.
- Pest: `tests/Feature/CatalogSyncTest.php` (Spelt fake em memória, com paginação).

## IA (LLM) — camada genérica (`App\Services\Ai`)

Chat/completion agnóstico de fornecedor. O código **nunca escolhe o modelo na chamada** — escolhe um **perfil** semântico e o `AiProvider` roteia para o driver certo (`config/ai.php`). Drivers: `openrouter`, `anthropic` (direto, pelo SDK oficial `anthropic-ai/sdk`) e `fake`; trocar = `AI_DRIVER`, sem tocar no chamador. Mesmo padrão do Gateway do Spelt (Contract + Drivers + Resolver + DTO).

```php
use App\Services\Ai\AiProvider;
use App\Services\Ai\DTO\AiRequest;

public function __construct(private readonly AiProvider $ai) {}

$res = $this->ai->driver('creative')->chat(
    AiRequest::make()->system('...')->user('...')->asJson()->maxTokens(2000)
);
$res->text;              // conteúdo
$res->json();            // decodifica (chamadas ->asJson())
$res->usage->totalTokens;
```

- `AiRequest` é fluente e **não tem model** (`system()/user()/assistant()/temperature()/maxTokens()/asJson()`).
- `AiResponse`: `text`, `model`, `usage` (tokens — útil p/ o ledger de créditos), `finishReason`, `raw`, `json()`.
- Perfis (`config/ai.php`): `default` / `fast` / `creative` → cada um mapeia `driver`+`model`+params. Omitir o perfil usa `default`. Injetar `AiDriver` (em vez de `AiProvider`) dá o driver do perfil default.
- Falha (config/rede/parse) → `AiException` — o chamador decide o fallback.

**Config/ENV:** `AI_DRIVER` (`openrouter`, padrão, ou `anthropic`) e a chave dele (`OPENROUTER_API_KEY` ou `ANTHROPIC_API_KEY`) · `AI_MODEL`/`AI_MODEL_FAST`/`AI_MODEL_CREATIVE` · `OPENROUTER_BASE_URL`/`OPENROUTER_REFERER`/`OPENROUTER_TITLE` · `ANTHROPIC_BASE_URL` · `AI_TIMEOUT` · `AI_PROFILE`. Perfil: `timeout` substitui o do driver; `effort` só vale no driver `anthropic`.

**Driver `anthropic`** (veio da Fábrica de Lead, 2026-11-10):
- sem `AI_MODEL*`, o padrão dos perfis é `claude-opus-5-5` (`fast`: `claude-haiku-5-5`); o slug do OpenRouter não serve aqui;
- `temperature` não é enviada (os modelos atuais recusam com 400); `asJson()` vira instrução no system;
- o raciocínio do Opus 5.5 não desliga: o perfil regula com `effort` (`fast` em `low`), e ele conta no `max_tokens`, por isso os perfis têm teto maior nesse driver;
- `max_tokens` volta como `finishReason = 'length'` e recusa vira `AiException`; o SDK tenta de novo sozinho (2×) em 429 e 5xx;
- o preço é lido do array (`config('ai.pricing')[$model]`): o ponto de um nome como "claude-sonnet-5.5" partiria a chave na notação de ponto.

**Adicionar um fornecedor** (ex.: OpenAI direto): novo `Drivers\XDriver implements AiDriver` + entrada em `ai.drivers` + `case` no `AiProvider::driver()`. O chamador não muda.

**Log de uso (auditoria de custo — padrão do kit):** passe um `AiUsageContext` para `chat()` e o `AiUsageLogger` grava uma linha em **`ai_usage_logs`** (`App\Models\Ai\AiUsageLog`): tokens + custo USD (de `config('ai.pricing')`, por 1M tokens) + quem (`account_id`/`user_id`) + para quê (`action` + assunto polimórfico). À prova de falha (um erro de log nunca quebra a chamada). O caminho cru `driver()->chat()` NÃO loga.

```php
$ai->chat($request, 'creative', new AiUsageContext(
    action: 'studio.generation', accountId: $account->id,
    subjectType: $gen->getMorphClass(), subjectId: (string) $gen->getKey(),
));
```

**Testes:** perfil `fake` → `FakeDriver` (determinístico, sem rede) no caminho feliz; `Http::fake()` p/ exercitar o `OpenRouterDriver` (payload/headers/parse) e o log de uso; o `AnthropicDriver` usa o cliente do SDK, que o `Http::fake()` não alcança: `ai.drivers.anthropic.transporter` com um Guzzle de `MockHandler`. Ver `tests/Unit/Ai/`, `tests/Feature/Ai/AiUsageLogTest.php` e `tests/Feature/Ai/AnthropicDriverTest.php`.

> ⚠️ **Slug de modelo do OpenRouter:** confira o slug EXATO no OpenRouter — um inválido ou aposentado dá **HTTP 404** (≠ chave inválida, que dá 401); o motivo exato fica no `storage/logs/laravel.log` (`[AI] OpenRouter retornou erro`). Válidos em 2026-11-10: `anthropic/claude-sonnet-5.5`, `openai/gpt-4o-mini`. `anthropic/claude-sonnet-4` e `anthropic/claude-3.5-sonnet` saíram do ar. Lista atual: `curl -s https://openrouter.ai/api/v1/models` (pública, sem chave).

## Jobs — fila e connection SEMPRE no `__construct`

Aprendizado do Spelt (ref.: `api.spelt.com.br/app/Jobs/Webhook/DeliverWebhookJob.php`):
pinar `onConnection`/`onQueue` **no construtor**. Os métodos `queue()`/`connection()`
**não** são hooks do Laravel — definir por lá vira código morto e o job cai no `default`
em silêncio.

```php
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MeuJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(/* ... */)
    {
        $this->onConnection('redis');
        $this->onQueue(env('QUEUE_MEU_DOMINIO', 'default')); // genérico → 'default'
    }
}
```

- Fila de domínio via `env('QUEUE_X', 'default')` — o worker **precisa observar** essa fila;
  jobs genéricos usam `'default'` literal.
- **Gotcha de teste:** `onConnection('redis')` sobrescreve o `QUEUE_CONNECTION=sync` do
  phpunit. Por isso `TestCase::setUp()` força `queue.connections.redis.driver = 'sync'`,
  para o job pinado em `redis` rodar inline.

### O worker — Horizon no container `console`

Job só roda se um worker observar a fila. O kit já traz Horizon (`laravel/horizon`) sob
Supervisor, para o container `console` do deploy:

- **`.supervisord/Horizon.conf`** — programa do Supervisor que roda `php artisan horizon`.
  O `supervisord.conf` do deploy tem `[include] files = <app>/.supervisord/*.conf`, então
  todo `*.conf` daqui é carregado. ⚠️ O caminho dentro do `Horizon.conf` é específico do
  projeto — troque `api.spelt.dev` pelo diretório do seu app (mesmo find/replace do nome).
- **`config/horizon.php`** — `defaults.supervisor-1.queue` lista as filas observadas.
  **Some cada fila nova aqui** (senão o job é enfileirado mas nunca consumido). Já inclui
  `default` + `env('QUEUE_WEBHOOK')`.
- **Invariante de timeout:** `job.timeout` < timeout do supervisor Horizon (150) <
  `queue.connections.redis.retry_after` (180, em `config/queue.php`). Se um job passar do
  `retry_after` ainda rodando, o Redis o reenfileira e ele roda em **duplicidade** — mantenha
  o job idempotente e respeite a cascata.
- **CRON:** o mesmo container roda `schedule:run` via `.docker/Console/cron.d/crontab` no deploy. Os horários
  do `routes/console.php` são lidos em `config('app.schedule_timezone')` (America/Sao_Paulo); o `timezone` do
  app segue UTC.
- **Ambiente do Horizon:** sem `HORIZON_ENV`, vale o `APP_ENV`. Defina `HORIZON_ENV` só para forçar outro bloco
  do `config/horizon.php`.

Diagnóstico: `supervisorctl status`; log em `storage/logs/horizon.log`; `php artisan
horizon:status`. `Command "horizon" is not defined` = pacote não instalado (rode `composer install`).

**Gate do dashboard (`/horizon`):** protegido por **HTTP Basic Auth** (`HorizonBasicAuthMiddleware`,
anexado em `config/horizon.php`), não pelo gate `viewHorizon` por e-mail — a API é stateless por
token, sem sessão de operador, e o gate padrão deixa a rota **aberta em `local`**. Credenciais em
`HORIZON_BASIC_AUTH_USERNAME/PASSWORD`; **sem elas o dashboard fica trancado (401)**, fail-safe.
Padrão herdado do Spelt.

## Ray (myray.app) — depurador visual (dev)

`spatie/laravel-ray` (require-dev) + `config/ray.php`. O container roda na VM, então
`RAY_HOST` (no `.env`) é o **IP do Mac na LAN**, não `localhost`. Sem `RAY_HOST` cai em
`localhost` (inócuo). Use `ray($var)` no código para inspecionar; desligue em CI com
`RAY_HOST=` vazio ou `RAY_ENABLED=false`.

## Padrão de resposta JSON (herdado do Spelt)

| Situação | HTTP | Formato |
|---|---|---|
| Listagem / item | 200/201 | `{"data": ...}` |
| Regra de negócio violada | 400 | `{"message": "..."}` |
| Validação | 422 | `{"message": "...", "errors": {...}}` |

Use os helpers da `Http\Controllers\Controller` (`ok()`, `fail()`).

## CRUD e rotas — convenções (herdadas do Spelt)

> Ref.: `api.spelt.com.br/docs/technical/crud.md` + `data-access-patterns.md`.

Quando o produto construir CRUDs sobre o kit:
- **Regex ULID na rota** para models com ULID (`Account`, `User`):
  `->where(['id' => '(?i)[0123456789ABCDEFGHJKMNPQRSTVWXYZ]{26}'])`.
  (`Billing\Subscription`/`Billing\CreditLedger` são auto-increment — não aplicar.)
- **Isolamento SEMPRE**: `forCurrentAccount()` em TODA consulta; `injectAccountId()`
  antes do `create()`. Nunca `where('account_id', $manual)` onde o scope existe —
  omitir é o principal vetor de vazamento entre contas.
- **Update = patch parcial** (valida/atualiza só os campos enviados; omitidos mantêm o valor).
- **Respostas** via helpers da `Controller`: `ok()` (200), `created()` (201),
  `fail()` (400, `{message}`), `notFound()` (404, `{error}`); validação → 422 automático.

## Config vs env — `env()` só em `config/`

Fora de `config/` (models, services, jobs de lógica), leia `config()`, nunca `env()`:
com `config:cache` o `.env` não é lido e `env()` cai no default. Ex.: o TTL do token de
sessão vive em `config('services.spelt.session_ttl_days')`.
*(Exceção replicada do Spelt: o nome da fila nos Jobs usa `env('QUEUE_X','default')` — é
variável de ambiente do container, não valor de config.)*

## Enums — padrão de dados (nunca constantes)

Todo campo de **status/tipo** é um **backed enum** em `app/Enums/{Status,Type}/{Domínio}/`
(ex.: `Status\Billing\SubscriptionStatus`, `Type\Billing\CreditType`), com **cast no model**
(`'status' => SubscriptionStatus::class`). Assim o valor **viaja tipado** por
Service/Controller/JSON (serializa para o `value` automaticamente) e o `match` fica
exaustivo — o que constante de classe NÃO entrega.

- **Validação** (ao criar FormRequests): `Rule::enum(SubscriptionStatus::class)`.
- **Ingestão de valor externo** (ex.: status vindo da API do Spelt no reconcile): use
  `SubscriptionStatus::tryFrom($v)` — enum é estrito; `from()` estoura em valor desconhecido.

## Registro de acesso — Marco Civil, art. 15

A lei manda o produto guardar data, hora e IP de uso por 6 meses, em sigilo. O login acontece no Spelt e é
registrado lá; o kit registra o **uso**, que o Spelt não vê (depois do SSO, o navegador fala direto com a API).

- `RecordAccessLog` (grupo `api`, no `terminate`) → `Services\Core\Account\AccessLogService` →
  `core_account_access_logs` (`Models\Core\Account\AccessLog`). Rota nova com `auth:api` entra sozinha.
- Uma linha por usuário, IP, porta e dia, com o primeiro e o último uso (UTC); uma gravação por minuto por chave.
- **Pessoa, não conta:** cada linha é de um membro (ver "Membros e papéis"). Na sessão de suporte do Spelt, a linha
  grava também quem do Seller usou (`impersonator_*`), separada do uso do membro; o `--email` do
  `account:access-log` acha as duas.
- **IP real:** é o `$request->ip()`, levado ao cliente pelo padrão do Spelt (abaixo).
- **Porta de origem (CGNAT):** coluna pronta, gravada como 0. Repassar a porta pelo Cloudflare foi adiado em
  2026-11-05; quando entrar, é configuração (`ACCESS_LOG_PORT_HEADER`), sem código.
- **Retenção:** 7 meses, no `model:prune` diário. Sem FK para o usuário: a identidade vai copiada na linha, e o
  registro sobrevive à remoção. Produto que elimina dados de conta cancelada deixa esta tabela de fora.
- **Sigilo:** nenhuma rota expõe a tabela (há teste). Consulta: `php artisan account:access-log --email=… --from=… --to=…`.

### IP do cliente atrás do Cloudflare — padrão do Spelt

Cadeia em produção: cliente → Cloudflare → proxy do Coolify (Traefik) → nginx da imagem → php-fpm. O Traefik do
Coolify apaga o `X-Forwarded-For` que o Cloudflare montou; sem tratamento, `$request->ip()` é a borda do Cloudflare
(registro de acesso errado, `throttle` num balde único).

- `config/trustedproxy.php` (lido pelo `TrustProxies`): `REMOTE_ADDR` (o proxy) + as faixas do Cloudflare,
  versionadas. `TRUSTED_PROXIES` no env substitui a lista inteira (produto sem Cloudflare, outro balanceador).
- `ResolveCloudflareClientIp` (fim do stack global): usa o `CF-Connecting-IP` só quando a cadeia termina na borda do
  Cloudflare. Quem bate na origem por fora é registrado pelo próprio IP.
- `php artisan proxies:audit` prova os cinco cenários (há teste); `--upstream` compara as faixas com as publicadas,
  toda segunda em produção.
- ⚠️ Seguro porque a porta 80 do container não é publicada. "Ports Mapping" no Coolify para a API passa por aqui.

## Eliminação de dados depois do cancelamento (LGPD)

`account:purge-cancelled` roda todo dia e enfileira um `PurgeAccountJob` por conta cancelada há mais que o prazo
(`ACCOUNT_PURGE_RETENTION_DAYS`, 90 por padrão; zero desliga). O prazo conta do `billing_subscriptions.cancelled_at`
e tem de bater com os Termos do produto.

- **Sai** (`Services\Core\Account\AccountPurgeService`): tokens, exportações (linha e arquivo), avisos enviados pelo Spelt, log de IA, usuários
  e as tabelas do produto. **Fica:** a `Account` (com `purged_at`), o espelho da assinatura, o ledger (zerado por
  uma linha de fechamento), as devoluções de crédito e os registros de acesso, que saem pelo `model:prune`.
- **Tabela nova do produto com `account_id`** entra no `productPlan()` do serviço (filho antes do pai) ou no
  `KEPT_TABLES`. Um teste lê o schema e falha enquanto ela não estiver num dos dois.
- Conta com consumo de crédito ainda não enviado ao Spelt espera o `spelt:credit:flush`. Quem volta, usa e
  cancela de novo abre um prazo novo.
- Conferir antes: `php artisan account:purge-cancelled --dry-run`.

## Exportação — a máquina está pronta, faltam os tipos

Exportar é assíncrono: o pedido vira uma LINHA em `exports`, o job gera o arquivo, e a tela
acompanha até "Pronto". Sem a linha, o cliente clica, nada acontece na tela, e ele clica de
novo — três vezes, gerando três varreduras da mesma base.

Para o produto exportar alguma coisa, são **dois passos**:

```php
// 1. app/Services/Export/Exporters/LeadExporter.php
class LeadExporter extends Exporter
{
    public function headings(): array { return ['CNPJ', 'Empresa', 'Pontuação']; }

    public function query(): Builder
    {
        // ⚠️ Sem forCurrentAccount(): o job roda fora de uma requisição.
        return Lead::query()
            ->where('account_id', $this->accountId())
            ->when($this->hasFilter('status'), fn ($q) => $q->where('status', $this->filter('status')))
            ->orderBy('id');   // chunk sem ordem estável repete ou pula linha
    }

    public function map(Model $row): array { return [$row->cnpj, $row->company_name, $row->score]; }
}

// 2. app/Services/Export/ExportCatalog.php
'lead' => ['label' => 'Leads', 'exporter' => LeadExporter::class,
           'formats' => self::FORMATS, 'ttl_days' => 7],
```

Não há passo 3: fila, arquivo (CSV e XLSX por streaming), prazo, expurgo, download autenticado
e a tela de Exportações já funcionam. Na Platform, o botão é
`<x-shared.export-button type="lead" filters="exportFilters()" />`.

### O que o kit já decidiu por você

| Decisão | Por quê |
|---|---|
| Um pedido em aberto por tipo, por conta | Exportar varre a base. Três cliques em "não aconteceu nada" seriam três varreduras competindo pela mesma fila. |
| `expires_at` no PEDIDO, renovado na conclusão | A exportação que falha nunca chegaria à conclusão — e ficaria no histórico para sempre. O prazo conta de quando o arquivo passou a existir. |
| `export:purge` diário, também para arquivo órfão | Um CSV de leads é dado pessoal de terceiros parado em disco. Linha apagada à mão ou banco restaurado deixam arquivo que consulta nenhuma encontraria. |
| Download pelo controller, disco privado | Guardar a URL pública do bucket na linha significa que qualquer um com o link baixa a base de outra conta, para sempre, sem sessão. |
| Transição por atribuição direta, não `update()` | Mass assignment respeita o `$fillable`, e campo esquecido lá some **em silêncio**. Foi assim que, num produto que serviu de modelo, toda exportação que falhava perdia a mensagem de erro. |
| Job despachado por `ExportService`, não pelo `boot()` do model | `created` disparando job é invisível: quem lê o controller não vê que ali começa trabalho, e um seed exporta sem querer. |

> ⚠️ **Permissão do disco `exports`.** O arquivo é escrito pelo worker da fila e lido pelo
> PHP-FPM — processos de usuários DIFERENTES. Com o padrão do Flysystem a pasta nasce `0700` e
> pertence a quem a criou: o FPM não consegue nem entrar, `exists()` responde false, e a tela
> mostra "Pronto" para sempre sem oferecer o download. `config/filesystems.php` fixa
> `0755`/`0644` — e isso não torna nada público, porque não há rota servindo a pasta.
>
> Nenhum teste pega isso: `Storage::fake` roda no mesmo processo e com o mesmo usuário. O que
> a suíte trava é a configuração.

## Storage de objetos — um cliente S3 e as envs `STORAGE_*`

Arquivo que o cliente envia mora num bucket: o disco do contêiner some a cada deploy. O cliente veio do Spelt
(2026-12-22) e atende qualquer provedor que fale S3. **Homologados: MinIO em DEV, DigitalOcean Spaces e AWS S3 em
produção.** Spec, tabela de envs por provedor, policy da AWS e o roteiro de adoção num produto derivado:
`docs/technical/object-storage.md`, no repositório do kit.

- **Peças:** `config/storage.php` (`STORAGE_*`) → `App\Contracts\Storage\BucketInterface` →
  `App\Services\Storage\S3CompatibleBucket` (bind em `AppServiceProvider::resolveBucketAdapter()`).
- 🔴 **Injete o `BucketInterface` no construtor.** Nunca instancie o `S3CompatibleBucket` num controller ou service
  de domínio, e nunca `env()` fora de `config/`.
- 🔴 **Provedor é dado, nunca classe nem `if`.** O que distingue MinIO, Spaces e AWS é valor de env: endpoint,
  região, `STORAGE_PATH_STYLE` (bucket no caminho, só o MinIO) e `STORAGE_ACL` (`false` na AWS, que nasce com ACL
  desligada e recusa o envio que traz `x-amz-acl`).
- 🔴 **Objeto público mora sob `public/`** (`BucketInterface::PUBLIC_PREFIX`), o resto sob `private/`. É o prefixo
  que o bucket libera para leitura: por ACL no Spaces, por policy na AWS e no MinIO.
- 🔴 **Depois de mexer em `STORAGE_*`: `php artisan storage:check`** (no Coolify, env só entra com Redeploy). Ele
  recusa bucket vazio e endpoint com o bucket no host antes de chamar o provedor, e faz a sonda: envio privado,
  leitura, URL pré-assinada, **privado recusado sem assinatura** (acusa bucket inteiro público), envio público aberto
  pela URL gravada, listagem e exclusão. Ambiente novo de DEV: `storage:check --create` (cria o bucket com leitura
  pública só de `public/*`; em produção se recusa). Produto em que todo uso é privado: `storage:check --skip-public`.
- **Credencial própria:** `STORAGE_KEY`/`STORAGE_SECRET`. Não reaproveite a `AWS_*` de outro serviço.
- **Sem `STORAGE_BUCKET`** o produto sobe normalmente e o envio de arquivo fica desligado, com o motivo na tela.
  Web, worker e scheduler precisam das mesmas chaves.
- **Testes:** `Tests\Support\Storage\InMemoryBucket::fake()` troca o contrato por um bucket em memória e liga o
  storage na config; o teste pergunta `keys()`, `has()`, `acl()`, `body()`. O `phpunit.xml` zera `STORAGE_*`: o
  `.env` de DEV aponta para o MinIO de verdade, e teste nenhum sai para a rede. O cliente em si é testado com
  `Aws\MockHandler` (`tests/Unit/Storage/S3CompatibleBucketTest.php`).
- A exportação segue no disco `exports` (`config/filesystems.php`): o arquivo dela vence em dias.

## Anexos — a máquina está pronta, faltam os usos

Para o produto aceitar arquivo em algum lugar, é **um passo**: uma entrada em
`app/Services/File/AttachmentCatalog.php`.

```php
'deal' => [
    'label' => 'Arquivos do negócio',
    'model' => Deal::class,          // o dono; a tabela dele tem `account_id` (ou é a própria Account)
    'public' => false,               // true = imagem aberta pela URL do bucket
    'max_files' => 10,
    'max_kilobytes' => 10240,
    'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'docx', 'xlsx'],
    // opcionais: 'replace' => true (no limite, o novo tira o mais antigo: avatar, logo)
    //            'admin_only' => true (só quem administra a conta envia e exclui)
],
```

Não há passo 2: envio, limite, download conferindo a conta, exclusão, limpeza e eliminação da conta já funcionam.
Na Platform, o cartão é `<x-shared.attachments type="deal" owner="deal.id" />`.

| Rota (`auth:api` + `spelt.access`) | O que faz |
|---|---|
| `GET /api/file/attachments?type=&id=` | Arquivos do dono, limites do uso, `enabled`/`disabled_reason`, `can_manage` |
| `POST /api/file/attachments` (multipart: `type`, `id`, `file`) | Envia. Fora do que o uso aceita: 422 em `errors.file`; limite, storage desligado ou provedor fora: 400 |
| `GET /api/file/attachments/{id}/download` | Entrega o arquivo em fluxo, com o nome original. Objeto sumido: 410 |
| `DELETE /api/file/attachments/{id}` | Apaga a linha e o objeto |
| `PUT /api/file/uploads/{token}` (sem credencial) | Recebe o arquivo no endereço de uso único. Ver "Quem só manda JSON" abaixo |

### O que o kit já decidiu por você

| Decisão | Por quê |
|---|---|
| Objeto antes da linha no envio, linha antes do objeto na exclusão | Falha no meio deixa no máximo um objeto sem linha, que a limpeza recolhe. O contrário mostraria na tela um arquivo que não abre. |
| Chave `{private\|public}/attachments/{conta}/{uso}/{dono}/{id}.{ext}` | Leva id, nunca o nome: nome de cliente tem acento, barra e dado pessoal. A conta logo depois da raiz deixa a eliminação da conta apagar tudo com dois prefixos. |
| Privado só sai pela API | Devolver a URL do bucket, mesmo assinada, entrega o arquivo a quem receber o link, sem sessão e sem registro de acesso. |
| Público só para imagem (`png`, `jpg`, `jpeg`, `webp`, `gif`) | O público é servido pelo bucket a qualquer um, para sempre. PDF de cliente não mora ali; HTML e SVG servidos pelo bucket viram página com script (o kit não tem o `SvgSanitizer` do Spelt). Uso público com outra extensão lança `LogicException`. |
| `extensions` **e** `mimes` na validação | A primeira olha o nome, a segunda o conteúdo: executável renomeado para `.pdf` cai na segunda. |
| Limite por dono conferido sob trava no dono | Dois envios simultâneos não passam do limite. |
| Dono procurado DENTRO da conta | O `id` vem da tela. Dono de outra conta responde 404; anexo de outra conta, 403. |
| `attachment:purge` diário, só dentro de `attachments/` | Apaga objeto sem linha com mais de 1 h e linha cujo dono não existe mais. O que o produto grava no bucket por conta própria usa outra raiz (`private/media/…`) e não é tocado. Uso que saiu do catálogo só gera aviso. |
| Sem hook de `deleting` no dono | Quem apaga o dono chama `AttachmentService::deleteFor($dono)`, à vista no service. Arquivo sumindo porque um seed apagou um model é efeito que ninguém vê. |

- **Dono do arquivo:** o model usa `Traits\Concerns\HasAttachments` (só a relação `attachments()`).
- **O que acontece depois** (o arquivo no histórico do registro): ouça `Events\File\AttachmentStored` e
  `AttachmentDeleted`. Saem dentro da transação, com o usuário, por qualquer caminho: o cartão da tela envia pela rota
  genérica, e regra escrita só num controller do produto não valeria para ele. Ouvinte síncrono, só banco; na
  exclusão, o dono pode não existir mais.
- **Quem pode enviar, ou outra rota** (a API pública do produto): escreva o controller do produto chamando
  `AttachmentService::store($uso, $dono, $arquivo, $usuario)`; o controller genérico é o caminho padrão, não o único.
- **Quem só manda JSON** (um agente pelo servidor MCP do produto): o controller do produto confere o acesso e chama
  `AttachmentUploadLinkService::create($uso, $dono, $usuario, $nome, $contexto)`. O endereço vale 10 minutos e uma
  tentativa, e já nasce preso ao dono; o arquivo vai por `curl -T arquivo.pdf "<endereço>"`, com as regras do uso, e a
  resposta traz o `checksum` (SHA-256). No envio, usuário, assinatura, papel e dono são lidos de novo; o que só o
  produto conhece (a conexão de API) entra por `AttachmentUploadLinkService::authorizeUsing()`. O kit não cria endereço
  por rota nenhuma.
- **Eliminação da conta:** `file_attachments` já está no plano do `AccountPurgeService`, e os objetos dos dois
  prefixos da conta saem depois do commit.
- **Arquivo grande:** o envio lê o arquivo inteiro na memória (`putObject`). O teto é o `max_kilobytes` do uso e o
  limite de upload do PHP e do nginx. Para vídeo e afins, o contrato tem multipart com URL pré-assinada por parte.
- **Usos de exemplo:** só em `local`, o catálogo traz `example_document`, `example_avatar` e `example_contract`
  (`AttachmentCatalog::examples()`), que sustentam a tela `/dev/attachments` da Platform. Apague o método quando
  declarar o primeiro uso de verdade.
- Testes: `tests/Feature/AttachmentTest.php` e `AttachmentUploadLinkTest.php` (usos de mentira com
  `AttachmentCatalog::fake()` + `InMemoryBucket`).

---

## Estado da execução (Fase 1 — API completa)

- ✅ **Bloco 1**: esqueleto + camada de dados (models com docblocks ricos, migrations,
  factories, `Scope`/`Authorization`, `ProductProvisioner`).
- ✅ **Bloco 2**: `Services\Spelt\{SpeltClient,WebhookProcessor}` + `Services\Billing\{CreditService,EntitlementService}`
  + `Services\Core\Account\AccountService`, `Jobs\Spelt\ProcessWebhookJob`, controllers
  `Spelt\{WebhookController,SsoController}`, middleware `EnsureSpeltAccess` +
  `VerifySpeltWebhookSecret`, rotas `/spelt/webhook` + `/spelt/sso` + grupo `spelt.access`,
  command `spelt:reconcile` (hourly). **18 testes Pest verdes.**
- ⬜ **Próximo**: o **Platform** (front que consome esta API).

Rodar a suíte: `docker --context vm-docker-code exec -e TEST_LANE=auto -w /var/www/html/api.spelt.dev kit-php-api php artisan test`
