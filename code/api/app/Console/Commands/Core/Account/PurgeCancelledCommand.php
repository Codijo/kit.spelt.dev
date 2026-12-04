<?php

namespace App\Console\Commands\Core\Account;

use App\Jobs\Core\Account\PurgeAccountJob;
use App\Models\Core\Account\Account;
use App\Services\Billing\CreditService;
use App\Services\Core\Account\AccountPurgeService;
use Illuminate\Console\Command;

/**
 * Elimina os dados de uso das contas canceladas há mais tempo que o prazo de retenção
 * (`config('account.purge.retention_days')`, 90 dias por padrão).
 *
 * Roda todo dia (routes/console.php) e enfileira um PurgeAccountJob por conta no prazo. O que sai
 * e o que fica está no AccountPurgeService.
 *
 *   php artisan account:purge-cancelled --dry-run
 *   php artisan account:purge-cancelled --account=01M1P7WFZGF0E570YSHYJ7376K --sync
 */
class PurgeCancelledCommand extends Command
{
    protected $signature = 'account:purge-cancelled
        {--account= : ULID de uma conta específica}
        {--dry-run  : lista as contas no prazo e o que sairia de cada uma, sem apagar}
        {--sync     : elimina agora, no processo atual, em vez de enfileirar}';

    protected $description = 'Elimina os dados de uso das contas canceladas há mais tempo que o prazo de retenção.';

    public function handle(AccountPurgeService $purge, CreditService $credits): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($purge->retentionDays() <= 0) {
            $this->warn('Eliminação desligada (ACCOUNT_PURGE_RETENTION_DAYS <= 0).');

            return self::SUCCESS;
        }

        $accounts = $purge->dueAccounts($this->option('account') ?: null);

        if ($dryRun || $this->option('sync')) {
            $this->line('Banco: <comment>'.config('database.connections.mysql.database').'</comment>');
        }

        if ($accounts->isEmpty()) {
            $this->info("Nenhuma conta no prazo de eliminação ({$purge->retentionDays()} dias).");

            return self::SUCCESS;
        }

        if ($dryRun) {
            foreach ($accounts as $account) {
                $this->report($account, $purge->inventory($account), $credits->pendingUsage($account));
            }

            $this->info("[DRY-RUN] {$accounts->count()} conta(s) no prazo. Nada foi apagado.");

            return self::SUCCESS;
        }

        if (! $this->option('sync')) {
            $accounts->each(fn (Account $account) => PurgeAccountJob::dispatch($account->id));
            $this->info("{$accounts->count()} conta(s) enfileirada(s) para eliminação.");

            return self::SUCCESS;
        }

        foreach ($accounts as $account) {
            $result = $purge->purge($account);

            match ($result['status']) {
                'purged' => $this->report($account, $result['removed'], 0),
                'pending_usage' => $this->warn("{$account->id}: consumo de crédito ainda não enviado ao Spelt; fica para depois."),
                default => $this->line("{$account->id}: fora do prazo."),
            };
        }

        return self::SUCCESS;
    }

    /** @param array<string,int> $rows */
    private function report(Account $account, array $rows, int $pendingUsage): void
    {
        $this->newLine();
        $this->line("<info>{$account->name}</info> ({$account->id}) · cancelada em {$account->subscription->cancelled_at->format('d/m/Y')}");

        $this->table(['Tabela', 'Linhas'], collect($rows)->filter()->map(fn ($n, $table) => [$table, $n])->values());

        if ($pendingUsage > 0) {
            $this->warn("  {$pendingUsage} crédito(s) consumido(s) ainda não enviados ao Spelt: a eliminação espera o spelt:credit:flush.");
        }
    }
}
