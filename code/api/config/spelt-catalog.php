<?php

/**
 * Catálogo comercial do produto no Spelt — a tabela que o `spelt:catalog:sync` confere e grava.
 *
 * ESTE É O ARQUIVO QUE VOCÊ EDITA ao copiar o kit. O command é genérico e não muda:
 * ele lê tudo daqui, cria no Spelt o que falta (idempotente por slug) e relata o que diverge.
 *
 * Por que existe: o Spelt é a fonte de verdade de plano/entitlement/crédito (spec §9).
 * Sem catálogo lá, o produto não tem o que sincronizar e NADA do fluxo comercial é
 * testável — nem SSO, nem entitlement, nem crédito. É o primeiro passo de um produto novo,
 * antes do `dev:spelt-purchase`.
 *
 * Este arquivo é a fonte do que o Spelt DEVERIA ter: mudar um preço ou limite é editar aqui,
 * rodar `spelt:catalog:sync --dry-run` e, conferido o relatório, `--sync-values`. Sem
 * `--sync-values`, o que foi editado na tela do Spelt é mantido e aparece como divergência.
 *
 * Os valores abaixo são um EXEMPLO plausível. Troque tudo.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Categoria de plano  (obrigatória na prática)
    |--------------------------------------------------------------------------
    | É o que faz o produto APARECER no portal Customer do Spelt. O dashboard do
    | cliente lista categorias com `show_on_dashboard = true` e `status = active`,
    | e usa `app_url` como o link "Acessar".
    |
    | ⚠️ Sem categoria vinculada ao plano, o cliente assina, paga, é provisionado —
    | e não tem por onde entrar no produto. É uma falha silenciosa: tudo parece
    | certo até alguém tentar usar. O mesmo vale para `app_url` vazio: preencha
    | `PRODUCT_PLATFORM_URL` no .env (o sync avisa quando falta).
    |
    | Requer a External API do Spelt com os campos de dashboard em `/plan-category`
    | (`app_url`, `icon_url`, `show_on_dashboard`, `dashboard_order`, `group_name`)
    | e o `PUT /plan-category/{id}` para idempotência.
    */
    'category' => [
        'slug' => 'meu-produto',
        'name' => 'Meu Produto',
        'description' => 'Descreva em uma linha o que o cliente recebe.',
        'color' => '#4F46E5',
        'app_url' => env('PRODUCT_PLATFORM_URL'),
        'icon_url' => env('PRODUCT_ICON_URL'),
        'show_on_dashboard' => true,
        'dashboard_order' => 1,
        'group_name' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tipo de crédito
    |--------------------------------------------------------------------------
    | A unidade consumível do produto. O Spelt concede e expira; o produto debita
    | ao entregar valor (spec §8.6).
    |
    | Deixe `null` se o produto for só de capacidade (sem quota consumível) — o
    | command entende e pula a franquia nos planos. O sync só CRIA o tipo: a
    | External API não tem update dele, ajuste de nome é na tela do Spelt.
    */
    'credit_type' => [
        'slug' => 'credit',
        'name' => 'Crédito',
        'description' => 'Unidade de entrega do produto: 1 crédito = 1 operação.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validade da franquia
    |--------------------------------------------------------------------------
    | Dias de validade de cada lote de créditos do ciclo, contados da concessão
    | (PlanCreditGrant.expiry_days). 0 = nunca expira. `null` = o sync não confere
    | e mantém o que estiver no Spelt. Um plano pode ter a própria validade em
    | `credit_expiry_days` dentro dele.
    */
    'credit_expiry_days' => null,

    /*
    |--------------------------------------------------------------------------
    | Trial
    |--------------------------------------------------------------------------
    | `days` vira `trial_days` de TODOS os planos; `credits` vira `trial_value` do
    | PlanCreditGrant (modo `fixed`). Use `days => 0` para catálogo sem trial.
    |
    | Dimensione o trial para ser CONSUMIDO dentro do prazo: crédito de trial que
    | sobra é COGS de aquisição pago sem o cliente ver o produto funcionando.
    */
    'trial' => [
        'days' => 7,
        'credits' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Anual
    |--------------------------------------------------------------------------
    | Desconto (%) sobre 12× o mensal. `null` = só mensal. Com valor, todo plano
    | pago ganha a recorrência anual (ex.: 16.66667 = paga 10 meses).
    */
    'annual_discount' => null,

    /*
    |--------------------------------------------------------------------------
    | Troca de plano pelo próprio cliente
    |--------------------------------------------------------------------------
    | O portal Customer do Spelt só deixa o cliente subir/descer de plano se o
    | plano de DESTINO permitir. Sem estas chaves a troca é recusada.
    | Estado estrutural: o sync grava sempre, sem `--sync-values`, e preserva as
    | outras chaves de `settings` que só a tela configura. Deixe `[]` para o sync
    | não tocar em `settings`.
    */
    'self_service' => [
        'allow_customer_upgrade' => true,
        'allow_customer_downgrade' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Legados
    |--------------------------------------------------------------------------
    | Slugs que saíram da tabela: o sync os ARQUIVA (não exclui — quem já assina
    | segue no plano). Plano ou feature fora da tabela e fora daqui não é tocado.
    */
    'legacy' => [
        'plans' => [],
        'features' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Features de capacidade (entitlements)
    |--------------------------------------------------------------------------
    | O que NÃO é crédito: tetos estáticos do plano. Viram o snapshot em
    | `billing_subscriptions.entitlements`, lido por `$account->entitlement(...)`.
    |
    | Convenção de slug: `plan-feature-<coisa>`, em inglês e no SINGULAR.
    */
    'features' => [
        'plan-feature-user' => ['name' => 'Usuários', 'description' => 'Usuários vinculados à conta.'],
        // 'plan-feature-project' => ['name' => 'Projetos', 'description' => '…'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Degraus de plano
    |--------------------------------------------------------------------------
    | `credits` é a franquia recorrente (PlanCreditGrant.quantity).
    |
    | ⚠️ Sem `credits`, o cliente PAGANTE recebe 0 por ciclo e trava assim que a
    | cortesia do trial acaba (spec §8.6). Não existe coluna `value` no plano — se
    | a franquia recorrente ficar em branco, ninguém avisa.
    |
    | Todo plano declara TODAS as features — o sync recusa a tabela incompleta.
    | `price` null = sob contrato (sem preço de vitrine); `price` 0 = gratuito.
    | `visibility` padrão: public. `credit_expiry_days` e `settings` dentro do plano
    | valem por cima dos globais (ex.: gratuito com
    | `'settings' => ['max_purchases_per_customer' => 1]`).
    |
    | `note` não vai para o Spelt; é anotação de conferência.
    */
    'plans' => [
        'starter' => [
            'name' => 'Starter',
            'price' => 97.00,
            'credits' => 100,
            'features' => [
                'plan-feature-user' => 2,
            ],
        ],
        'pro' => [
            'name' => 'Pro',
            'price' => 297.00,
            'credits' => 500,
            'popular' => true,
            'features' => [
                'plan-feature-user' => 10,
            ],
        ],
    ],
];
