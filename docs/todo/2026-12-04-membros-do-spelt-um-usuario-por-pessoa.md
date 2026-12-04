# Refletir os membros da conta do Spelt: um usuário por pessoa, com papel e revogação

> **Data:** 2026-12-04 · **Status:** concluída em 2026-12-04 · **Escopo:** `code/api` e `code/platform`
> **Vizinhos:** `docs/technical/starter-kit.md` §2, §6.2 e §20 (o que fica no Spelt)

## Contexto

Hoje todo login por SSO cai no mesmo usuário (`tenant_email`): `AccountService::upsertFromSso()`
ignora o `user` do payload. Consequências:

- quem é removido do time no Spelt continua entrando, porque não existe usuário próprio para inativar;
- o registro de acesso grava a mesma pessoa para o time inteiro, e a sessão de suporte do Seller
  ("Entrar como Cliente") aparece como se fosse o cliente.

A Fábrica de Lead resolveu em 2026-11-09 (`ddaa8af`, 33 arquivos): `MemberSync`,
`spelt:members:reconcile` de hora em hora, eventos `seller.customer.user.created|updated|removed`,
papel (`UserRole`), middleware `account.admin`, e o `impersonation` gravado no token e no registro
de acesso.

## Decisão (2026-12-04)

Entra tudo: um usuário por pessoa, papel, revogação e o registro da sessão de suporte. O kit não abre
sessão de suporte; só registra, no token e no registro de acesso, a que o Spelt já abre. O spec
(§2, §6.2 e §20) passa a dizer isso. O enum de papel e o `decidesSpend()` da Fábrica têm texto do
produto e entram genéricos.

## Escopo

- API: `MemberSync`, comando de reconcile, eventos de membro, `role` e campos de impersonation,
  SSO pelo `user` do payload (403 para membro inativo, 401 para membro de outro customer).
- Platform: ler `role`, `is_admin` e `impersonation` do `/me` e do SSO.

## Aceite

- Membro removido no Spelt não consegue mais entrar nem usar token antigo.
- Dois membros da mesma conta geram dois usuários e dois registros de acesso distintos.

## Entregue

- API: `MemberSync`, `spelt:members:reconcile` (de hora em hora, minuto 20), eventos
  `seller.customer.user.created|updated|removed`, `UserRole` com `managesAccount()` (genérico, no lugar do
  `decidesSpend()`), middleware `account.admin` (no `portal-link`), SSO pelo `user` do payload (403 inativo, 401 de
  outro customer) e `impersonation` gravado no token e em `core_account_access_logs`.
- Webhook de conta deixou de criar usuário; o usuário antigo é adotado pelo membro de mesmo e-mail ou desativado
  pelo reconcile.
- Platform: `role`, `isAdmin` e `impersonation` no store `me`, faixa de sessão de suporte e a mensagem do 403 no
  retorno do SSO e no link do portal.
- Migrations `2026_12_04_000002` (`role`) e `2026_12_04_000003` (`impersonator_*`), ainda não aplicadas em DEV.
- Testes: `tests/Feature/MemberTest.php` (17). Spec §2 (decisão 16), §6.2, §8.1, §8.2 e §20 atualizados.

---
💻 · G · sem dependências · ref: Fábrica de Lead `ddaa8af`
