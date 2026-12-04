# Enviar notificações do produto pelo Spelt, com idempotência pelo fato

> **Data:** 2026-12-04 · **Status:** concluída em 2026-12-04 · **Escopo:** `code/api` (`SpeltClient`, service, job, tabela)

## Contexto

O Spelt oferece ao Seller o envio de notificações ao cliente
(`Seller/External/v1/Notification`), com `Idempotency-Key` obrigatória e sem prazo de validade. O kit
não tem essa peça. Quem a implementa no próprio produto tende a gerar uma chave aleatória por
tentativa, e cada retry vira um segundo e-mail.

A iPORTO entregou o padrão em 2026-12-02 (`3b65cd37`): `SpeltClient::sendNotification()`, tabela com a
chave derivada do fato, `ProductNotifier`, job com 6 tentativas e backoff, flag
`SPELT_NOTIFICATIONS_ENABLED`, contrato documentado e 30 casos de teste.

## Escopo

- Portar cliente, tabela, service, job, config e teste.
- O `SpeltClient` do kit devolve `null` + `lastError()`; o envio precisa ler `code` e `Retry-After`.
  Se entrar `retry()`, ele não pode repetir resposta 4xx.

## Aceite

- O mesmo fato notificado duas vezes gera um envio só.
- Falha transitória é repetida; 4xx de validação não é.

## Entregue

- `SpeltClient::sendNotification()`: null na falha, com `code` e `retry_after` no `lastError()`. Sem `retry()`.
- Tabela `spelt_product_notifications` (migration em `database/migrations/Spelt/`), `Models\Spelt\ProductNotification`
  e `ProductNotificationStatus`. Sai na eliminação de dados da conta (`AccountPurgeService::plan()`).
- `Services\Spelt\ProductNotifier` (`notify()`, `deliver()`, `giveUp()`, `keyFor()`) e
  `Jobs\Spelt\ProductNotificationJob` (6 tentativas, backoff, `Retry-After`), na fila `QUEUE_SPELT_NOTIFICATION`.
- Ponto de extensão: `Enums\Type\Spelt\ProductNotificationEvent`, com um `case` de exemplo. Os avisos da iPORTO não
  vieram.
- `SPELT_NOTIFICATIONS_ENABLED` (padrão `false`) em `config/services.php` e no `.env.example`.
- Contrato em `docs/technical/spelt-product-notifications.md` e seção no `code/api/CLAUDE.md`.
- Aceite: `tests/Feature/ProductNotificationTest.php`, 34 casos.
- Falta rodar a migration em cada ambiente (`php artisan migrate`).

---
💻 · M · sem dependências · ref: iPORTO `3b65cd37`
