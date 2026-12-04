# Trocar o `dev:spelt-catalog` pelo `spelt:catalog:sync`

> **Data:** 2026-12-04 · **Status:** concluída em 2026-12-04 · **Escopo:** `code/api` (`Console/Commands`, `SpeltClient`, `config/spelt-catalog.php`)
> **Vizinhos:** `docs/technical/starter-kit.md` §6.2 ("Catalog CRUD" fica no Spelt)

## Contexto

O comando do kit que cria o catálogo do produto no Spelt tem quatro defeitos, todos já corrigidos na
Fábrica de Lead (`c3c68f1`, `59454c2`):

- `findBySlug` lê só a primeira página da listagem. Com mais de 20 itens não acha o slug e cria duplicata.
- `upsertPlan` sobrescreve por `PUT` o que foi editado na tela do Spelt.
- `attachCreditGrant` nunca atualiza a franquia nem a validade.
- recusa rodar em produção, onde o catálogo também precisa nascer.

Junto: o `.env.example` não declara `PRODUCT_PLATFORM_URL` nem `PRODUCT_ICON_URL`, que o
`config/spelt-catalog.php` lê. Sem `app_url`, o cliente assina e não tem link para entrar.

## Escopo

- Portar `Spelt/CatalogSyncCommand` e os métodos paginados do `SpeltClient`.
- Portar `CatalogSyncTest`.
- Registrar no spec que o comando é cliente da External API, não CRUD de catálogo.

## Aceite

- Rodar o comando duas vezes contra um catálogo com mais de 20 itens não cria duplicata.
- Edição feita na tela do Spelt sobrevive a uma nova execução.

## Entregue

- `app/Console/Commands/Spelt/CatalogSyncCommand.php` (`spelt:catalog:sync`, com `--dry-run`, `--sync-values` e
  `--force`) no lugar do `Dev/SpeltCatalogCommand.php`, removido.
- `SpeltClient`: `listCatalog()` (todas as páginas), `createCatalogItem`, `updateCatalogItem`, `listPlanFeatures`,
  `linkPlanFeature`, `listPlanCreditGrants`, `upsertPlanCreditGrant`; o `get()` passou a aceitar query.
- `config/spelt-catalog.php` segue com o catálogo de exemplo, agora com `credit_expiry_days`, `annual_discount`,
  `self_service` e `legacy`.
- `.env.example` declara `PRODUCT_PLATFORM_URL` e `PRODUCT_ICON_URL`.
- `tests/Feature/CatalogSyncTest.php` (13 casos, Spelt fake em memória): duas execuções contra 120 itens por
  recurso sem escrita nem duplicata; edição da tela mantida sem `--sync-values`.
- Spec (§6.2, §8.4, §21, §22.1), `code/api/CLAUDE.md` e `README.md` atualizados.
- Não foi executado contra nenhum Spelt real: só a suíte, com `Http::fake`.

---
💻 · G · sem dependências · ref: Fábrica de Lead `c3c68f1`, `59454c2`
