<?php

namespace App\Services\Core\Account;

use App\Enums\Type\Billing\CreditType;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use App\Models\Export\Export;
use App\Services\Billing\CreditService;
use App\Services\File\AttachmentService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Elimina os dados de uso da conta depois do cancelamento (LGPD).
 *
 * O prazo é o `config('account.purge.retention_days')` (90 dias por padrão), contado de quando o
 * cancelamento valeu (`billing_subscriptions.cancelled_at`, gravado pelo SubscriptionSync). Ele tem
 * de bater com o que os Termos e a Política de Privacidade do produto prometem.
 *
 * ── O que sai e o que fica ───────────────────────────────────────────────
 *
 * Sai tudo o que o cliente criou ou usou: exportações (linha e arquivo), anexos (linha e objeto no
 * bucket), log de IA, usuários, tokens e as tabelas do produto (productPlan()). Se ele voltar, é como se nunca tivesse sido cliente.
 * Saem também os avisos enviados pelo Spelt (`spelt_product_notifications`): o que foi dito ao
 * cliente é dado de uso. A chave de idempotência continua valendo no Spelt, então um fato antigo
 * detectado de novo devolve o disparo de antes e não reenvia o e-mail.
 *
 * Fica:
 *  - a `Account`, que é o vínculo com o Spelt: voltar com um plano novo reativa a mesma conta;
 *  - o espelho da assinatura (`billing_subscriptions`), que é o Spelt quem decide;
 *  - o ledger de créditos, como registro de que ele foi cliente. Uma linha de fechamento zera o
 *    saldo, para o histórico não entrar na conta de quem voltar (o ledger é a reserva do saldo e a
 *    base da conferência do reconcile);
 *  - as devoluções de crédito (`billing_credit_refunds`), que são histórico de cobrança como o ledger. O
 *    assunto que motivou sai com as tabelas do produto; a linha guarda só o motivo, a referência e a quantidade;
 *  - os registros de acesso (`core_account_access_logs`), que a lei manda guardar por 6 meses. Saem
 *    sozinhos no `model:prune`, 7 meses depois do uso (AccessLog).
 *
 * Remoção física (`DB::table()->delete()`), não soft delete: dado que fica marcado como apagado
 * continua sendo dado guardado.
 */
class AccountPurgeService
{
    /**
     * Tabelas com `account_id` que ficam de propósito (ver o docblock da classe). Toda outra tabela
     * com `account_id` tem de estar no plan(): há teste que lê o schema e cobra, para uma tabela
     * nova não guardar dado de ex-cliente em silêncio.
     */
    public const KEPT_TABLES = ['billing_subscriptions', 'billing_credit_ledger', 'billing_credit_refunds', 'core_account_access_logs'];

    public function __construct(
        private readonly CreditService $credits,
        private readonly AttachmentService $attachments,
    ) {}

    /** Prazo em dias; zero ou negativo desliga a eliminação. */
    public function retentionDays(): int
    {
        return (int) config('account.purge.retention_days', 90);
    }

    /** Contas com o prazo vencido e ainda não eliminadas desde o último cancelamento. */
    public function dueAccounts(?string $accountId = null): Collection
    {
        if ($this->retentionDays() <= 0) {
            return new Collection;
        }

        return Account::query()
            ->when($accountId, fn ($q) => $q->whereKey($accountId))
            ->whereHas('subscription', fn ($s) => $s
                ->where('has_access', false)
                ->whereNotNull('cancelled_at')
                ->where('cancelled_at', '<=', now()->subDays($this->retentionDays())))
            ->with('subscription')
            ->orderBy('id')
            ->get()
            ->filter(fn (Account $account) => $this->isDue($account))
            ->values();
    }

    /**
     * A conta está no prazo de eliminação?
     *
     * Conferido de novo dentro do purge(): o job pode estar na fila quando a assinatura volta.
     * `purged_at` anterior ao `cancelled_at` quer dizer cliente que voltou, usou e cancelou de
     * novo: novo prazo, nova eliminação.
     */
    public function isDue(Account $account): bool
    {
        $subscription = $account->subscription;
        $days = $this->retentionDays();

        if ($days <= 0 || ! $subscription || $subscription->hasAccess() || ! $subscription->cancelled_at) {
            return false;
        }

        if ($subscription->cancelled_at->gt(now()->subDays($days))) {
            return false;
        }

        return $account->purged_at === null || $account->purged_at->lt($subscription->cancelled_at);
    }

    /** As tabelas que a eliminação esvazia, na ordem em que esvazia. */
    public function purgedTables(): array
    {
        return array_keys($this->plan(new Account));
    }

    /**
     * Quanto sai, tabela por tabela. É o que o `--dry-run` mostra.
     *
     * @return array<string,int>
     */
    public function inventory(Account $account): array
    {
        return array_map(fn (callable $rows) => $rows()->count(), $this->plan($account));
    }

    /**
     * Elimina os dados de uso da conta.
     *
     * Conta com consumo de crédito ainda não confirmado pelo Spelt fica para depois: apagar a
     * conta não apaga o consumo pendente, e ele ainda vai ser enviado (spelt:credit:flush).
     *
     * @return array{status: 'purged'|'not_due'|'pending_usage', removed: array<string,int>}
     */
    public function purge(Account $account): array
    {
        $account->loadMissing('subscription');

        if (! $this->isDue($account)) {
            return ['status' => 'not_due', 'removed' => []];
        }

        if ($this->credits->pendingUsage($account) > 0) {
            return ['status' => 'pending_usage', 'removed' => []];
        }

        // Os arquivos saem DEPOIS do commit: arquivo apagado não volta com o rollback.
        $files = Export::where('account_id', $account->id)->whereNotNull('file_path')->get();

        $removed = DB::transaction(function () use ($account) {
            $removed = array_map(fn (callable $rows) => $rows()->delete(), $this->plan($account));

            $this->closeLedger($account);
            $account->forceFill(['purged_at' => now()])->save();

            return $removed;
        });

        $files->each->deleteFile();
        // Os anexos da conta no bucket, pelos dois prefixos dela (privado e público).
        $this->attachments->deleteAccountFiles($account->id);
        CreditService::forgetBalance($account);

        return ['status' => 'purged', 'removed' => $removed];
    }

    /**
     * Zera o saldo do ledger com uma linha de fechamento, sem apagar o histórico.
     *
     * O lançamento é do tipo `expire` e não vai ao Spelt (só o `consume` é reportado).
     */
    private function closeLedger(Account $account): void
    {
        $balance = $this->credits->ledgerBalance($account);

        if ($balance === 0) {
            return;
        }

        $account->creditLedger()->create([
            'type' => CreditType::EXPIRE,
            'amount' => -$balance,
            'meta' => ['event' => 'account_purge'],
        ]);
    }

    /**
     * ── Ponto de extensão do produto ─────────────────────────────────────
     *
     * As tabelas do produto, na ordem em que saem: filho antes do pai (FK RESTRICT quebra a ordem
     * errada; com CASCADE a tabela sairia de qualquer jeito, mas a contagem por tabela só é
     * verdadeira com cada uma apagada explicitamente).
     *
     *   return [
     *       'lead_contacts' => $byAccount('lead_contacts'),
     *       'lead_leads' => $byAccount('lead_leads'),
     *       // tabela sem `account_id`, alcançada pelo pai:
     *       'icp_rules' => fn () => DB::table('icp_rules')->whereIn('icp_id', $ids('icp_icps')),
     *   ];
     *
     * Dado fora do banco (arquivo, índice de busca) sai no purge(), depois do commit, como os arquivos
     * de exportação. Arquivo enviado pelo módulo de Anexos já sai sozinho; objeto que o produto grava
     * no bucket por conta própria (fora da raiz `attachments/`) é apagado aqui pelo produto.
     *
     * @param  callable(string): (callable(): Builder)  $byAccount  linhas da tabela com o `account_id` da conta
     * @param  callable(string): Builder  $ids  subconsulta com os `id` da tabela para a conta
     * @return array<string, callable(): Builder>
     */
    protected function productPlan(Account $account, callable $byAccount, callable $ids): array
    {
        return [];
    }

    /**
     * O que sai, na ordem em que sai: o do produto primeiro, e os usuários por último, porque as
     * tabelas do produto costumam apontar para eles.
     *
     * @return array<string, callable(): Builder>
     */
    private function plan(Account $account): array
    {
        $id = $account->id;
        $byAccount = fn (string $table) => fn () => DB::table($table)->where('account_id', $id);
        $ids = fn (string $table) => DB::table($table)->where('account_id', $id)->select('id');

        return [
            'personal_access_tokens' => fn () => DB::table('personal_access_tokens')
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', $ids('core_account_users')),
            'exports' => $byAccount('exports'),
            'file_attachments' => $byAccount('file_attachments'),
            ...$this->productPlan($account, $byAccount, $ids),
            'spelt_product_notifications' => $byAccount('spelt_product_notifications'),
            'ai_usage_logs' => $byAccount('ai_usage_logs'),
            'core_account_users' => $byAccount('core_account_users'),
        ];
    }
}
