# Eliminar os dados da conta depois do cancelamento

> **Data:** 2026-12-04 · **Status:** aberta, pede decisão · **Escopo:** `code/api`
> **Vizinhos:** `SubscriptionSync::trackCancellation()` (entregue em 2026-12-04: grava `cancelled_at`)

## Contexto

O kit já tem retenção de webhooks (90 dias) e de registro de acesso, mas não o ciclo de vida da
conta: nada elimina os dados de quem cancelou (LGPD). A base para isso existe desde 2026-12-04, com
o `cancelled_at` gravado quando o cancelamento valeu.

A Fábrica de Lead tem o desenho (`574299b`): `AccountPurgeService` com a lista de tabelas mantidas,
`PurgeAccountJob`, comando `account:purge-cancelled` agendado, coluna `purged_at` e um teste que lê
o schema e cobra cada tabela com `account_id`.

## Decisão pendente

O prazo. Na Fábrica são 90 dias, promessa dos Termos dela. No kit o prazo precisa ser configurável
e o padrão precisa de uma decisão.

## Escopo

- Núcleo genérico: users, tokens, exports, logs de uso de IA, fechamento do ledger.
- Ponto de extensão para as tabelas do produto.
- Teste de schema que falha quando nasce uma tabela com `account_id` sem decisão de eliminação.

## Aceite

- Conta cancelada há mais que o prazo tem os dados eliminados e `purged_at` gravado.
- Conta reativada antes do prazo não é tocada.

---
💻 · M–G · depende da decisão acima · ref: Fábrica de Lead `574299b`
