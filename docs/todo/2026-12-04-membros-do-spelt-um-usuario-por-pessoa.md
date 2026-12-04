# Refletir os membros da conta do Spelt: um usuário por pessoa, com papel e revogação

> **Data:** 2026-12-04 · **Status:** aberta, pede decisão · **Escopo:** `code/api` e `code/platform`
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

## Decisão pendente

O spec do kit lista "Impersonation" entre o que fica no Spelt. O que a Fábrica fez não abre sessão
de suporte: só registra a que o Spelt já abre. Confirmar se esse registro entra no kit, e ajustar o
spec. O enum de papel e o `decidesSpend()` da Fábrica têm texto do produto e precisam ficar genéricos.

## Escopo

- API: `MemberSync`, comando de reconcile, eventos de membro, `role` e campos de impersonation,
  SSO pelo `user` do payload (403 para membro inativo, 401 para membro de outro customer).
- Platform: ler `role`, `is_admin` e `impersonation` do `/me` e do SSO.

## Aceite

- Membro removido no Spelt não consegue mais entrar nem usar token antigo.
- Dois membros da mesma conta geram dois usuários e dois registros de acesso distintos.

---
💻 · G · depende da decisão acima · ref: Fábrica de Lead `ddaa8af`
