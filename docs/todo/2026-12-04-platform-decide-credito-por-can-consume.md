# Usar o `can_consume` do Spelt no Platform e no `/me`

> **Data:** 2026-12-04 · **Status:** aberta · **Escopo:** `code/api` (`/me`), `code/platform` (`stores/me.js`)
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
- **Decisão pendente:** como `can_consume` convive com o consumo pendente. O `balance()` do kit
  desconta o `pendingUsage()`; o `canConsume()` usa a leitura do Spelt em cache, sem descontar
  (até 5 minutos de atraso). No pré-pago isso permite passar do saldo dentro dessa janela. A iPORTO
  aceitou o atraso. Opções: aceitar igual, ou recusar localmente quando
  `net_available - pendingUsage() < 0` e o Spelt não informa excedente.

## Aceite

- Conta pós-pago com saldo negativo e `can_consume = true` não vê aviso de créditos esgotados.
- Conta com `can_consume = false` vê o aviso e a ação de consumo fica desabilitada com o motivo.

---
💻 · M · depende da decisão acima · ref: iPORTO `27e21e27`
