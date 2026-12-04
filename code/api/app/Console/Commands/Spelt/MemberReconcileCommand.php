<?php

namespace App\Console\Commands\Spelt;

use App\Models\Core\Account\Account;
use App\Services\Core\Account\MemberSync;
use App\Services\Spelt\SpeltClient;
use Illuminate\Console\Command;

/**
 * Confere os usuários de cada conta contra os membros no Spelt (`GET /customer/{id}/user`) — a rede de segurança dos
 * webhooks `seller.customer.user.*`. Cobre o evento perdido e o que o Spelt não emite: a troca de dono, que muda os
 * outros membros em massa.
 *
 * Quem não está na lista, ou não está `active`, fica inativo e sem token. É também o que desativa o usuário antigo
 * com o e-mail da conta que nenhum membro adotou. Conta que o Spelt não responde (as do `dev:token` em DEV) é pulada:
 * sem a lista, ninguém é desativado.
 */
class MemberReconcileCommand extends Command
{
    protected $signature = 'spelt:members:reconcile
        {--account= : ULID de uma conta específica}';

    protected $description = 'Confere os usuários de cada conta com os membros do cliente no Spelt.';

    public function handle(SpeltClient $spelt, MemberSync $members): int
    {
        $accounts = Account::query()
            ->whereNotNull('spelt_tenant_id')
            ->whereNull('purged_at')
            ->whereHas('users')
            ->when($this->option('account'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        $applied = $deactivated = $skipped = 0;

        foreach ($accounts as $account) {
            $list = $spelt->getCustomerUsers($account->spelt_tenant_id);

            if ($list === null) {
                $skipped++;

                continue;
            }

            $result = $members->reconcile($account, $list);
            $applied += $result['applied'];
            $deactivated += $result['deactivated'];

            if ($result['deactivated'] > 0) {
                $this->line("  account={$account->id}: {$result['deactivated']} usuário(s) desativado(s)");
            }
        }

        $this->info("Contas: {$accounts->count()} · membros conferidos: {$applied} · desativados: {$deactivated} · sem resposta do Spelt: {$skipped}.");

        return self::SUCCESS;
    }
}
