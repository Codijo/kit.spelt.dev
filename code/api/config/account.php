<?php

/*
|--------------------------------------------------------------------------
| Ciclo de vida da conta
|--------------------------------------------------------------------------
|
| O que acontece com os dados de quem cancelou (App\Services\Core\Account\AccountPurgeService).
|
*/

return [

    'purge' => [
        // Dias entre o cancelamento valer (`billing_subscriptions.cancelled_at`) e a eliminação dos
        // dados de uso. Tem de bater com o que os Termos e a Política de Privacidade do produto
        // prometem. Zero ou negativo desliga a eliminação.
        'retention_days' => (int) env('ACCOUNT_PURGE_RETENTION_DAYS', 90),
    ],

];
