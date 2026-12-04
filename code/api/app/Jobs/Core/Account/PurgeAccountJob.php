<?php

namespace App\Jobs\Core\Account;

use App\Models\Core\Account\Account;
use App\Services\Core\Account\AccountPurgeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Elimina os dados de uso de UMA conta com o prazo de retenção vencido (AccountPurgeService).
 *
 * Um job por conta: uma conta grande não segura a das outras, e uma falha fica isolada. Único
 * por conta, para o agendamento diário não empilhar duas eliminações da mesma. Idempotente: o
 * serviço confere o prazo de novo e, já eliminada, a conta não está mais no prazo.
 */
class PurgeAccountJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct(public string $accountId)
    {
        // Fila e conexão no construtor (padrão do CLAUDE.md). Job genérico: fila `default`.
        $this->onConnection('redis');
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->accountId;
    }

    public function handle(AccountPurgeService $purge): void
    {
        $account = Account::find($this->accountId);

        if (! $account) {
            return;
        }

        $result = $purge->purge($account);

        Log::info('account.purge', [
            'account_id' => $account->id,
            'status' => $result['status'],
            'removed' => array_filter($result['removed']),
        ]);
    }
}
