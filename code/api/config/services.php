<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Spelt — plataforma comercial/identidade
    |--------------------------------------------------------------------------
    |
    | O produto é CLIENTE da External API v1 do Spelt e recebe webhooks dele.
    | Ver docs/technical/starter-kit.md (§8, §13) no repo da API do Spelt.
    |
    */
    'spelt' => [
        'url'            => env('SPELT_API_URL', 'https://api.spelt.com.br'),
        'api_key'        => env('SPELT_API_KEY'),
        'webhook_secret' => env('SPELT_WEBHOOK_SECRET'),
        // TTL (dias) do token de sessão emitido após o SSO. Aqui (config), não no model —
        // env() fora de config/ quebra com config:cache.
        'session_ttl_days' => (int) env('SPELT_SESSION_TTL_DAYS', 30),

        // Notificações do produto (ProductNotifier): o aviso ao cliente por e-mail e sino,
        // disparado pelo Spelt. Contrato: docs/technical/spelt-product-notifications.md.
        //
        // Desligada por padrão em todo ambiente: o banco de DEV costuma ser cópia de produção,
        // e um fato detectado lá avisaria o cliente real. Em DEV, ligue só com a chave de teste
        // (`splt_test_`), que devolve o `preview` e não entrega. Quem lê a flag é só o job, no
        // worker; o fato é gravado do mesmo jeito com a emissão desligada.
        'notifications' => [
            'enabled' => (bool) env('SPELT_NOTIFICATIONS_ENABLED', false),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Produto (branding fixo — o kit atende UM Seller)
    |--------------------------------------------------------------------------
    */
    'product' => [
        'name' => env('PRODUCT_NAME', 'Meu Produto'),
        'logo' => env('PRODUCT_LOGO', '/img/logo.svg'),
        // Onde o Platform deste produto responde. Usada pelo `dev:token` para
        // imprimir um link clicável — cada instalação tem o próprio domínio.
        'platform_url' => rtrim((string) env('APP_PLATFORM_URL', 'http://localhost'), '/'),
    ],

];
