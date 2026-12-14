# Devolver crédito ao cliente por motivo, com teto pela franquia do plano

> **Data:** 2026-12-14 · **Status:** concluída em 2026-12-14 · **Escopo:** `code/api` (`Services\Billing`, `SpeltClient`,
> `spelt:credit:flush`, eliminação da conta)
> **Vizinhos:** `CreditService`, `CreditUsageReporter`, `AccountPurgeService::KEPT_TABLES`

## Contexto

Hoje o kit só gasta crédito: o Spelt concede (`credit.granted`), o produto consome e reporta. Nenhum produto tem como
**devolver** um crédito ao cliente quando a entrega falhou por um motivo que o produto aceita reconhecer.

A Fábrica de Lead precisou disso em 2026-12-14 (CONC-03): descartar um Lead com "Sem contato válido" devolve o crédito,
até 5% da franquia do plano por mês. O Otávio pediu que a peça já nascesse genérica e viesse para o kit, para os
outros produtos a usarem do mesmo jeito. Ela está pronta e testada na Fábrica; esta tarefa a traz para cá.

Outros usos que a mesma peça cobre sem código novo: uma falha do serviço que consumiu crédito sem entregar, ou um
resultado que o produto marca como inválido. Cada produto declara os seus motivos.

## Escopo

Trazer da Fábrica (`fabricadelead.com.br/.../api.fabricadelead.com.br`), sem nada de Lead:

- **`SpeltClient::grantCredit()`**: `POST /seller/external/v1/credit/grant` com `customer_id`, `credit_type_id`,
  `quantity`, `expiry_days`, `metadata` e o header `Idempotency-Key` (o Spelt guarda 24 h). O crédito chega ao ledger
  pelo `credit.granted` de sempre.
- **`Services\Billing\CreditRefundService`**:
  - `request(Account, reason, reference, quantity = 1, ?Model subject, meta)` → `CreditRefundOutcome`
    (`not_allowed`, `already`, `cap_reached`, `requested`). Reserva a vaga sob `Cache::lock` por conta e despacha o job;
  - `send(CreditRefund)`: idempotente, chave `credit-refund:{reference}`, com a validade do lote do plano
    (`spelt-catalog.plans.<slug>.credit_expiry_days`, senão a global);
  - `allowance(Account, reason)` `{enabled, cap, used, remaining, cycle_ends_at}`, para a tela dizer antes do clique;
  - `cycle()`: o mês da franquia, do `current_period_end` para trás em passos de um mês. O anual tem teto por mês.
    A Fábrica cai no mês do calendário pelo `BusinessDay`, que o kit não tem: aqui, o mês de `now()` em
    `app.business_timezone` ou UTC;
  - o tipo de crédito pelo slug do `spelt-catalog.credit_type`, em cache de 1 dia (só o que achou).
- **Política por produto** em `config/credits.php › refunds`: `'<motivo>' => ['cap_percent' => N]`, teto em % da
  franquia do plano (`spelt-catalog.plans.<slug>.credits`, não a customizada). No kit a lista vem **vazia**: sem
  motivo, nada é devolvido. **Sem env para ligar**, padrão do projeto.
- **Tabela `billing_credit_refunds`** (`Models\Billing\CreditRefund`): `account_id`, `reason`, `reference` (única por
  conta), `quantity`, `subject_type`/`subject_id` (texto, sem FK, serve a ULID e inteiro), `meta`, `requested_at`,
  `refunded_at`, `spelt_credit_id`, `attempts`. Entra na `KEPT_TABLES`: é histórico de cobrança, como o ledger.
- **`Jobs\Billing\SendCreditRefundJob`**: uma tentativa, não lança (fila inline não derruba a requisição).
- **`spelt:credit:flush`** reenvia o pendente há mais de 5 min com a mesma referência e avisa o que passou de 1 h.
- **Platform:** nada obrigatório. A Fábrica mostra o teto ao lado do motivo; o padrão (`credit_refunds` por motivo na
  resposta) fica descrito no `CLAUDE.md` para o produto copiar.
- Nota no `CLAUDE.md` da API, na seção de Crédito.

## Aceite

- Motivo fora da política não devolve, e a política vazia do kit não muda nada em quem já usa o kit.
- Dentro do teto, 1 pedido = 1 concessão no Spelt, mesmo com a referência repetida ou o job e o flush juntos.
- No teto, `cap_reached` e nada vai ao Spelt.
- O teto do anual conta por mês da franquia.
- Spelt fora do ar: o pedido fica pendente e o flush o confirma depois, sem duplicar.
- Pest sem rede (`Http::fake`), com um motivo de teste no config: os casos acima e o `AccountPurgeTest` com a tabela
  nova na `KEPT_TABLES`.

---
💻 · M · sem dependências (a External API do Spelt já tem o `credit/grant`) · ref: Fábrica de Lead, CONC-03,
`docs/todo/2026-12-14-repor-o-credito-do-lead-descartado-sem-contato-valido.md` e `tests/Feature/CreditRefundTest.php`
