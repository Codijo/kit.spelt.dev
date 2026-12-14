<?php

namespace App\Services\Billing;

use App\Enums\Status\Billing\CreditRefundOutcome;
use App\Jobs\Billing\SendCreditRefundJob;
use App\Models\Billing\CreditRefund;
use App\Models\Core\Account\Account;
use App\Services\Spelt\SpeltClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Devolução de crédito ao cliente: o produto pede, o Spelt concede (`credit/grant` da External API) e o lote chega ao
 * ledger pelo `credit.granted` de sempre. Veio da Fábrica de Lead (2026-12-14), onde o Lead descartado com "Sem
 * contato válido" devolve o crédito; aqui nada sabe do assunto que motivou.
 *
 * **A política é do produto** (`config/credits.php` › `refunds`): cada motivo que devolve crédito, com o teto em
 * percentual da franquia do plano por mês da franquia. Motivo fora da lista não devolve (`NOT_ALLOWED`). No kit a
 * lista vem vazia.
 *
 * - **O teto** segue a franquia do plano (`spelt-catalog.plans.<slug>.credits`), não a customizada na assinatura.
 * - **O ciclo** é o mês da franquia: do `current_period_end` para trás, em passos de um mês. O anual, que recebe a
 *   franquia mês a mês, tem teto por mês, como o mensal. Sem `current_period_end`, o mês do calendário.
 * - **A vaga** é a linha em `billing_credit_refunds`, criada no pedido sob trava por conta: dois pedidos seguidos não
 *   passam juntos do teto enquanto o Spelt não responde.
 * - **A referência** é a idempotência, única por conta e enviada ao Spelt como `Idempotency-Key`. Quem pede escolhe
 *   (na Fábrica, `lead:{id}:{entrega}`, para a reentrega poder devolver de novo o crédito novo).
 * - **O envio** vai pelo `SendCreditRefundJob` e, se falhar, pelo `spelt:credit:flush`.
 */
class CreditRefundService
{
    /** Pendente há mais que isso: o flush avisa, porque o cliente já foi informado da devolução. */
    public const STUCK_AFTER_MINUTES = 60;

    /** O flush só pega o que o job já teve tempo de enviar. */
    private const RETRY_AFTER_MINUTES = 5;

    private const CREDIT_TYPE_CACHE_KEY = 'spelt:credit-type-id:';

    public function __construct(private readonly SpeltClient $spelt) {}

    /** O motivo devolve crédito neste produto? */
    public function allows(string $reason): bool
    {
        return config("credits.refunds.{$reason}") !== null;
    }

    /**
     * O teto do motivo no ciclo, para a tela dizer antes do clique.
     *
     * @return array{enabled: bool, cap: int, used: int, remaining: int, cycle_ends_at: string|null}
     */
    public function allowance(Account $account, string $reason): array
    {
        if (! $this->allows($reason)) {
            return ['enabled' => false, 'cap' => 0, 'used' => 0, 'remaining' => 0, 'cycle_ends_at' => null];
        }

        [$start, $end] = $this->cycle($account);
        $cap = $this->cap($account, $reason);
        $used = $this->usedBetween($account, $reason, $start, $end);

        return [
            'enabled' => true,
            'cap' => $cap,
            'used' => $used,
            'remaining' => max(0, $cap - $used),
            'cycle_ends_at' => $end->toIso8601String(),
        ];
    }

    /** O teto de cada motivo da política, por motivo: o bloco `credit_refunds` que a tela do produto lê. */
    public function allowances(Account $account): array
    {
        return collect(array_keys((array) config('credits.refunds', [])))
            ->mapWithKeys(fn (string $reason) => [$reason => $this->allowance($account, $reason)])
            ->all();
    }

    /** O teto de um motivo: o percentual da franquia do plano, em créditos, arredondado para baixo. */
    public function cap(Account $account, string $reason): int
    {
        $slug = $account->subscription?->plan_slug;
        $credits = $slug ? (int) config("spelt-catalog.plans.{$slug}.credits", 0) : 0;

        return intdiv($credits * (int) config("credits.refunds.{$reason}.cap_percent", 0), 100);
    }

    /**
     * O mês da franquia que contém `$at`.
     *
     * Cada limite é contado da renovação (`current_period_end` ± N meses), não do limite anterior: andar um mês de
     * cada vez a partir de um dia 31 escorregaria para o 30 e depois para o 28.
     *
     * @return array{0: Carbon, 1: Carbon} [início, fim)
     */
    public function cycle(Account $account, ?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy();
        $anchor = $account->subscription?->current_period_end?->copy();

        if ($anchor === null) {
            // Sem renovação conhecida, o mês do calendário no fuso do negócio.
            $start = $at->copy()->setTimezone(config('app.business_timezone') ?: 'UTC')->startOfMonth()->utc();

            return [$start, $start->copy()->addMonthNoOverflow()];
        }

        // A renovação de um anual está até 12 meses à frente; a de uma assinatura vencida, para trás.
        $k = 0;
        while ($this->shiftMonths($anchor, $k - 1)->greaterThan($at)) {
            $k--;
        }
        while ($this->shiftMonths($anchor, $k)->lessThanOrEqualTo($at)) {
            $k++;
        }

        return [$this->shiftMonths($anchor, $k - 1), $this->shiftMonths($anchor, $k)];
    }

    /**
     * Pede a devolução. Reserva a vaga do teto e manda o pedido ao Spelt.
     *
     * @param  string  $reference  idempotência, única por conta
     * @param  Model|null  $subject  o que motivou, para a tela achar a devolução
     */
    public function request(Account $account, string $reason, string $reference, int $quantity = 1, ?Model $subject = null, array $meta = []): CreditRefundOutcome
    {
        if (! $this->allows($reason)) {
            return CreditRefundOutcome::NOT_ALLOWED;
        }

        /** @var array{0: CreditRefundOutcome, 1: CreditRefund|null} $result */
        $result = Cache::lock("credit-refund:{$account->id}", 10)->block(5, function () use ($account, $reason, $reference, $quantity, $subject, $meta) {
            if (CreditRefund::where('account_id', $account->id)->where('reference', $reference)->exists()) {
                return [CreditRefundOutcome::ALREADY, null];
            }

            [$start, $end] = $this->cycle($account);

            if ($this->usedBetween($account, $reason, $start, $end) + $quantity > $this->cap($account, $reason)) {
                return [CreditRefundOutcome::CAP_REACHED, null];
            }

            return [CreditRefundOutcome::REQUESTED, CreditRefund::create([
                'account_id' => $account->id,
                'reason' => $reason,
                'reference' => $reference,
                'quantity' => $quantity,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'meta' => $meta ?: null,
                'requested_at' => now(),
            ])];
        });

        if ($result[1] !== null) {
            SendCreditRefundJob::dispatch($result[1]->id);
        }

        return $result[0];
    }

    /** Pede a concessão ao Spelt e confirma a devolução. Seguro para repetir: a chave é a referência. */
    public function send(CreditRefund $refund): bool
    {
        if ($refund->refunded_at !== null) {
            return true;
        }

        $account = $refund->account;
        $creditTypeId = $this->creditTypeId();

        if ($creditTypeId === null) {
            Log::warning('[Créditos] Devolução sem o tipo de crédito do Spelt', ['refund_id' => $refund->id]);

            return false;
        }

        $refund->increment('attempts');

        $result = $this->spelt->grantCredit(
            customerId: $account->spelt_tenant_id,
            creditTypeId: $creditTypeId,
            quantity: $refund->quantity,
            expiryDays: $this->expiryDays($account),
            idempotencyKey: "credit-refund:{$refund->reference}",
            metadata: ['reason' => $refund->reason, 'reference' => $refund->reference],
        );

        if ($result === null) {
            Log::warning('[Créditos] Devolução recusada ou sem resposta do Spelt; o flush tenta de novo', [
                'refund_id' => $refund->id, 'error' => $this->spelt->lastError(),
            ]);

            return false;
        }

        $refund->update(['refunded_at' => now(), 'spelt_credit_id' => isset($result['id']) ? (string) $result['id'] : null]);

        return true;
    }

    /** Devoluções ainda sem confirmação, que o job já teve tempo de enviar. */
    public function pending(?string $accountId = null): Collection
    {
        return CreditRefund::query()
            ->whereNull('refunded_at')
            ->where('requested_at', '<', now()->subMinutes(self::RETRY_AFTER_MINUTES))
            ->when($accountId, fn ($q) => $q->where('account_id', $accountId))
            ->with('account.subscription')
            ->get();
    }

    public function stuckCount(): int
    {
        return CreditRefund::query()
            ->whereNull('refunded_at')
            ->where('requested_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->count();
    }

    private function usedBetween(Account $account, string $reason, Carbon $start, Carbon $end): int
    {
        return (int) CreditRefund::query()
            ->where('account_id', $account->id)
            ->where('reason', $reason)
            ->where('requested_at', '>=', $start)
            ->where('requested_at', '<', $end)
            ->sum('quantity');
    }

    private function shiftMonths(Carbon $anchor, int $months): Carbon
    {
        return $months >= 0
            ? $anchor->copy()->addMonthsNoOverflow($months)
            : $anchor->copy()->subMonthsNoOverflow(-$months);
    }

    /**
     * A validade do lote do plano, a mesma de uma franquia; senão a global do catálogo. Sem um número de dias em
     * nenhuma das duas (`null` ou 0 = nunca expira), a de `credits.refund_expiry_days`: o `credit/grant` exige ≥ 1.
     */
    private function expiryDays(Account $account): int
    {
        $slug = $account->subscription?->plan_slug;

        foreach ([$slug ? config("spelt-catalog.plans.{$slug}.credit_expiry_days") : null, config('spelt-catalog.credit_expiry_days')] as $days) {
            if ((int) $days > 0) {
                return (int) $days;
            }
        }

        return max(1, (int) config('credits.refund_expiry_days', 90));
    }

    /** O ULID do tipo de crédito do produto no Spelt, pelo slug do catálogo. Só guarda em cache o que achou. */
    private function creditTypeId(): ?string
    {
        $slug = config('spelt-catalog.credit_type.slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $key = self::CREDIT_TYPE_CACHE_KEY.$slug;

        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }

        $id = collect($this->spelt->listCatalog('credit-type') ?? [])->firstWhere('slug', $slug)['id'] ?? null;

        if ($id !== null) {
            Cache::put($key, $id, now()->addDay());
        }

        return $id;
    }
}
