# Ler a assinatura completa no Spelt no login por SSO

> **Data:** 2026-12-08 · **Status:** aberta · **Escopo:** `code/api` (`Spelt\SsoController`)
> **Vizinhos:** `SubscriptionSync::mergeWithMirror()`, `SpeltClient::getCustomerSubscriptions()`, `spelt:reconcile`

## Contexto

O payload do SSO traz da assinatura só id, plano, status e fim do período. Ele não traz `features`, os limites que o
Seller customiza em "Features & Limites". Desde 2026-12-04, o `SubscriptionSync` mantém as `features` que o espelho
já tinha da mesma assinatura (`mergeWithMirror`). Isso evita desfazer o limite customizado a cada login, mas também
faz o login ignorar um limite novo: ele só chega pelo webhook ou pelo `spelt:reconcile` da hora seguinte.

Caso real na Fábrica de Lead (2026-12-08): o Seller subiu "Leads em aberto" de 30 para 300. O webhook
`seller.subscription.updated` ficou pendente no Spelt de DEV, que não tinha worker de fila. O cliente saiu e entrou de
novo, e o plano continuou em 30. Isso também acontece em PRD sempre que o webhook atrasa ou se perde.

## Escopo

- `SsoController::syncSubscription()` passa a ler `getCustomerSubscriptions($account->spelt_tenant_id)`, a mesma
  leitura do reconcile (com `features`, preço e `has_access`), e aplicar `SubscriptionSync::pick()` sobre ela.
- Sem resposta do Spelt (`null`, lista vazia ou exceção de rede), usa o payload do SSO, como hoje. A leitura é reforço,
  não condição: o login que o Spelt já validou não pode cair por ela. O `get()` do `SpeltClient` não captura falha de
  rede, então o controller envolve a chamada num `try/catch` e registra um `Log::warning`.
- O custo é uma chamada a mais por login.
- Nota no `CLAUDE.md` da API, junto da de `mergeWithMirror`.

Código de referência: Fábrica de Lead, `app/Http/Controllers/Spelt/SsoController.php` (`syncSubscription`).

## Aceite

- Pest (`SubscriptionOverridesTest`): com o espelho em 300, o SSO sem `features` e a lista do Spelt com override 3000,
  o login deixa os entitlements em 3000.
- Os testes de SSO e de membros que não fazem fake da rota `customer/{id}/subscription` continuam passando: a
  requisição sem fake cai no payload do SSO.

---
💻 · P · sem dependências · ref: Fábrica de Lead, `docs/todo/2026-12-08-ajustar-o-lead-e-o-login-depois-do-primeiro-uso-real.md`
