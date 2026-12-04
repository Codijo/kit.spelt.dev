# Trocar o `dev:spelt-catalog` pelo `spelt:catalog:sync`

> **Data:** 2026-12-04 · **Status:** aberta · **Escopo:** `code/api` (`Console/Commands`, `SpeltClient`, `config/spelt-catalog.php`)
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

---
💻 · G · sem dependências · ref: Fábrica de Lead `c3c68f1`, `59454c2`
