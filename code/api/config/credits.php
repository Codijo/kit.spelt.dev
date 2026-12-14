<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Devolução de crédito — a política do produto
    |--------------------------------------------------------------------------
    |
    | Cada motivo que devolve crédito ao cliente, com o teto em percentual da
    | franquia mensal do plano (`spelt-catalog.plans.<slug>.credits`, não a
    | customizada na assinatura), contado por mês da franquia. Motivo fora da
    | lista não devolve. A mecânica é App\Services\Billing\CreditRefundService.
    |
    | No kit a lista vem vazia: sem motivo, nada é devolvido. Não há env para
    | ligar: o produto declara os seus motivos aqui, e o teto precisa bater com o
    | que os Termos dele prometem. Exemplos:
    |
    |   'refunds' => [
    |       'no_contact' => ['cap_percent' => 5],     // entrega sem contato válido (Fábrica de Lead)
    |       'service_failure' => ['cap_percent' => 2], // o serviço consumiu e não entregou
    |   ],
    */
    'refunds' => [],

    /*
    |--------------------------------------------------------------------------
    | Validade do lote devolvido, quando o catálogo não tem uma
    |--------------------------------------------------------------------------
    |
    | O lote devolvido vence como a franquia do plano
    | (`spelt-catalog.plans.<slug>.credit_expiry_days`, senão a global). Quando
    | nenhuma das duas é um número de dias (`null` = mantém a do Spelt, 0 = nunca
    | expira), vale esta: o `credit/grant` do Spelt exige ao menos 1 dia.
    */
    'refund_expiry_days' => 90,

];
