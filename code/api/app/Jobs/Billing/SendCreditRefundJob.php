<?php

namespace App\Jobs\Billing;

use App\Models\Billing\CreditRefund;
use App\Services\Billing\CreditRefundService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Pede ao Spelt o crédito de uma devolução (CreditRefundService).
 *
 * Uma tentativa só, e ela não lança: a devolução que falha continua pendente e o `spelt:credit:flush` (a cada 5 min)
 * tenta de novo com a mesma referência. Lançar aqui derrubaria a requisição que pediu a devolução nos ambientes em
 * que a fila roda inline.
 */
class SendCreditRefundJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $refundId)
    {
        $this->onConnection('redis');
        $this->onQueue('default');
    }

    public function handle(CreditRefundService $refunds): void
    {
        if ($refund = CreditRefund::with('account.subscription')->find($this->refundId)) {
            $refunds->send($refund);
        }
    }
}
