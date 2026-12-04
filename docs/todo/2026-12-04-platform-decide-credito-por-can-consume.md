# Usar o `can_consume` do Spelt no Platform e no `/me`

> **Data:** 2026-12-04 · **Status:** concluída em 2026-12-04 · **Escopo:** `code/api` (`/me`), `code/platform` (`stores/me.js`)
> **Vizinhos:** `CreditService::canConsume()` (entregue em 2026-12-04)

## Contexto

Desde 2026-11-28 o Spelt tem excedente pós-pago: em plano com preço de excedente, consumir além do
lote é normal e vai para a fatura, até o `credit_limit`. A Partner API devolve `can_consume`, e o
integrador decide por ele, não pelo sinal do saldo.

A API do kit já expõe `CreditService::canConsume()`. O Platform ainda decide sozinho:
`code/platform/resources/js/stores/me.js:99` mostra "Seus créditos acabaram" quando
`creditBalance <= 0`. Um cliente pós-pago veria o aviso de esgotado podendo consumir.

## Escopo

- Expor `can_consume` no `/me`.
- `nudge()` do Platform passa a usar `can_consume`; o número exibido continua sendo o saldo.
- **Decidido em 2026-12-04:** `can_consume` do Spelt com trava local só no pré-pago. Sem excedente no
  plano, a conta não consome quando `net_available - pendingUsage()` fica negativo, mesmo com o Spelt
  ainda dizendo que pode (ele não enxerga o consumo pendente por até 5 minutos). No pós-pago vale só
  o Spelt. Já está em `CreditService::canConsume()`; falta o `/me` e o Platform.

## Aceite

- Conta pós-pago com saldo negativo e `can_consume = true` não vê aviso de créditos esgotados.
- Conta com `can_consume = false` vê o aviso e a ação de consumo fica desabilitada com o motivo.

---
💻 · P · sem dependências · ref: iPORTO `27e21e27`

## Entregue

- `/me` devolve `can_consume` e `credit_overage` (o plano tem excedente).
- `stores/me.js`: `nudge()` avisa de créditos esgotados só quando `can_consume` é falso ou, no pré-pago,
  quando o saldo zerou. Em plano com excedente, saldo baixo ou negativo não gera aviso.
- `consumeBlockReason()` dá o motivo para a tela desabilitar a ação que consome. O kit não tem ação de
  consumo própria; cada produto liga a sua.
