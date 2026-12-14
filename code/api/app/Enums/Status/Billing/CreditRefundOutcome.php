<?php

namespace App\Enums\Status\Billing;

/**
 * O que aconteceu com um pedido de devolução de crédito (`CreditRefundService::request()`).
 */
enum CreditRefundOutcome: string
{
    /** O motivo não está na política do produto (`config/credits.php` › `refunds`): não há devolução. */
    case NOT_ALLOWED = 'not_allowed';

    /** A mesma referência já foi pedida: nada novo. */
    case ALREADY = 'already';

    /** O teto do motivo no mês da franquia acabou: o fato que motivou vale, o crédito não volta. */
    case CAP_REACHED = 'cap_reached';

    /** Vaga reservada e pedido enviado ao Spelt. */
    case REQUESTED = 'requested';

    /** Algo para a tela dizer: o pedido entrou na política. */
    public function applies(): bool
    {
        return $this !== self::NOT_ALLOWED;
    }
}
