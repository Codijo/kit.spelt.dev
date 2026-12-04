<?php

namespace App\Services\Spelt;

use App\Contracts\ProductProvisioner;
use App\Enums\Status\Billing\SubscriptionStatus;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use App\Services\Billing\EntitlementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Fonte ÚNICA de verdade para refletir uma assinatura do Spelt no mirror local.
 *
 * Usado por SSO (baseline no login), Webhook (tempo real) e Reconcile (rede de segurança).
 * Todos passam por aqui para que o mapeamento seja idêntico — em especial:
 *
 *  - **Trial** conta como ATIVO. O mirror não tem status `trial` e o gate é `has_access &&
 *    status===ACTIVE` ([[Subscription::hasAccess]]); o trial tem acesso, então mapeia p/ ACTIVE.
 *    O front distingue trial por `trial_ends_at`.
 *  - **`has_access` autoritativo**: quando o Spelt informa (DTO/webhook), usa direto — cobre
 *    trial e carência de inadimplência. Sem ele (payload de SSO), deriva de active/trial.
 *  - **Leitura flexível de campos**: o SSO manda `id`/`current_period_ends_at`; o DTO da External
 *    v1 manda `id`/`current_period_end`/`trial_end`/`has_access`; o webhook mistura. Lê os dois.
 *  - **Mapa de status**: os valores do Spelt (`canceled`, `expired`, `paused`, `pending_payment`)
 *    não batem com o enum do produto — traduz explicitamente.
 *  - **Mais de uma assinatura viva na mesma conta**: a loja do Spelt não impede o cliente de ter um
 *    plano gratuito e um pago ao mesmo tempo, e o rebaixamento por inadimplência cancela a paga e
 *    cria a gratuita. Vale a viva mais cara ([[pick]]), e o webhook de OUTRA assinatura não
 *    sobrescreve a viva do espelho quando morreu ou é mais barata ([[apply]]). Achado na Fábrica de
 *    Lead (2026-11-28).
 *  - **Payload parcial não apaga o que o completo trouxe**: o SSO manda só id, plano, status e fim
 *    do período. Para a MESMA assinatura, o que ele não traz (`features`, preço) é mantido do
 *    payload anterior ([[mergeWithMirror]]); sem isso, cada login devolvia o snapshot de
 *    entitlements aos limites do plano e desfazia o limite customizado pelo Seller.
 */
class SubscriptionSync
{
    /** Status do Spelt em que a assinatura dá acesso por si. */
    public const LIVE_STATUSES = ['active', 'trial'];

    /** Campos que só o payload completo (webhook, External API) traz, e o SSO não. */
    private const KEPT_FROM_MIRROR = ['features', 'final_price', 'total_price'];

    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly ProductProvisioner $provisioner,
    ) {}

    /**
     * Qual assinatura da lista do Spelt vale para a conta: a viva mais cara (empate: a mais nova, pelo id); sem
     * nenhuma viva, a primeira. Mesma escolha no SSO, no reconcile e na fatura paga.
     */
    public static function pick(array $subscriptions): ?array
    {
        $live = array_values(array_filter($subscriptions, fn ($s) => is_array($s) && self::isLive($s)));

        usort($live, fn (array $a, array $b) => [self::price($b) ?? 0.0, (int) ($b['id'] ?? 0)] <=> [self::price($a) ?? 0.0, (int) ($a['id'] ?? 0)]);

        return $live[0] ?? ($subscriptions[0] ?? null);
    }

    /** A assinatura do payload dá acesso: o `has_access` do Spelt quando vem; senão, o status. */
    public static function isLive(array $data): bool
    {
        return array_key_exists('has_access', $data)
            ? (bool) $data['has_access']
            : in_array($data['status'] ?? null, self::LIVE_STATUSES, true);
    }

    /** Preço da assinatura no payload (`final_price` do DTO; `total_price` com a quantidade). Nulo sem ele. */
    public static function price(array $data): ?float
    {
        foreach (['final_price', 'total_price'] as $field) {
            if (isset($data[$field]) && is_numeric($data[$field])) {
                return (float) $data[$field];
            }
        }

        return null;
    }

    /** Aplica os dados de uma assinatura do Spelt no mirror. Idempotente. */
    public function apply(Account $account, array $data): Subscription
    {
        $sub = Subscription::firstOrNew(['account_id' => $account->id]);

        if ($this->outranked($sub, $data)) {
            Log::info('[Spelt] Assinatura paralela não sobrescreve a viva do espelho', [
                'account_id' => $account->id,
                'mirrored' => ['id' => $sub->spelt_subscription_id, 'price' => self::price($sub->raw ?? [])],
                'incoming' => ['id' => $data['id'] ?? $data['subscription_id'] ?? null, 'status' => $data['status'] ?? null, 'price' => self::price($data)],
            ]);

            return $sub;
        }

        $old = $sub->entitlements ?? [];
        $data = $this->mergeWithMirror($sub, $data);

        if (($id = $data['id'] ?? $data['subscription_id'] ?? null) !== null) {
            $sub->spelt_subscription_id = $id;
        }
        foreach (['plan_id', 'plan_name', 'plan_slug'] as $field) {
            if (($data[$field] ?? null) !== null) {
                $sub->{$field} = $data[$field];
            }
        }
        if (($period = $data['current_period_end'] ?? $data['current_period_ends_at'] ?? null) !== null) {
            $sub->current_period_end = $period;
        }
        if (($trialEnd = $data['trial_end'] ?? $data['trial_ends_at'] ?? null) !== null) {
            $sub->trial_ends_at = $trialEnd;
        }

        $rawStatus = $data['status'] ?? null;
        $sub->status = $this->mapStatus($rawStatus, $sub->status);
        $this->trackCancellation($sub, $rawStatus, $data);

        $sub->has_access = self::isLive($data);

        if ($sub->has_access) {
            $sub->activated_at ??= now();
        }

        $sub->raw = $data;
        $sub->save();

        $new = $this->entitlements->refresh($sub);
        if ($old != $new) {
            $this->provisioner->onPlanChanged($account, $old, $new);
        }

        return $sub;
    }

    /**
     * Completa o payload com o que o espelho já sabia da MESMA assinatura e o payload não traz. Chave presente
     * no payload sempre vence, mesmo vazia: é assim que a customização desfeita no Spelt chega (`features: []`).
     */
    private function mergeWithMirror(Subscription $sub, array $data): array
    {
        $incomingId = $data['id'] ?? $data['subscription_id'] ?? null;

        if (! $sub->exists || $incomingId === null || (string) $incomingId !== (string) $sub->spelt_subscription_id) {
            return $data;
        }

        return $data + array_intersect_key($sub->raw ?? [], array_flip(self::KEPT_FROM_MIRROR));
    }

    /**
     * O payload é de OUTRA assinatura, e a que o espelho guarda está viva? Então ele só manda se também estiver
     * vivo e valer pelo menos o mesmo: é o cliente subindo do gratuito para um pago pelo checkout. A renovação do
     * gratuito paralelo (mais barato) ou o cancelamento dele (morto) não podem trocar os limites nem cortar o acesso
     * de quem paga. Sem preço nos dois lados não há como comparar, e o payload vivo vale.
     *
     * A mesma assinatura (mesmo id) sempre manda, como sempre mandou: é assim que o cancelamento da paga chega e,
     * em seguida, a gratuita criada pelo rebaixamento assume (o espelho já não está vivo).
     */
    private function outranked(Subscription $sub, array $data): bool
    {
        $incomingId = $data['id'] ?? $data['subscription_id'] ?? null;

        if (! $sub->exists || $incomingId === null || $sub->spelt_subscription_id === null
            || (string) $incomingId === (string) $sub->spelt_subscription_id || ! $sub->hasAccess()) {
            return false;
        }

        if (! self::isLive($data)) {
            return true;
        }

        $current = self::price($sub->raw ?? []);
        $incoming = self::price($data);

        return $current !== null && $incoming !== null && $incoming < $current;
    }

    /**
     * Data em que o cancelamento VALEU: é a referência para qualquer prazo que o produto conte a partir do
     * cancelamento (retenção e eliminação de dados, por exemplo).
     *
     * - `cancellation_scheduled` não conta: o status segue `active` até o fim do período, e o
     *   acesso também.
     * - Preferência pelo `ends_at` do Spelt (quando o cancelamento valeu) sobre o `canceled_at`
     *   (quando foi pedido). Data no futuro é ignorada, e sem nenhuma vale o momento da transição.
     * - Gravada uma vez (`??=`): o reconcile reaplica o mesmo estado toda hora e não pode empurrar
     *   o prazo para frente.
     * - Volta a nula quando a assinatura volta a ativa. É também o que acontece quando o rebaixamento
     *   por inadimplência cria a assinatura gratuita: a conta segue viva no plano gratuito.
     */
    private function trackCancellation(Subscription $sub, ?string $rawStatus, array $data): void
    {
        if (in_array($rawStatus, self::LIVE_STATUSES, true)) {
            $sub->cancelled_at = null;

            return;
        }

        if (in_array($rawStatus, ['canceled', 'cancelled', 'expired'], true)) {
            $sub->cancelled_at ??= $this->cancellationDate($data) ?? now();
        }
    }

    private function cancellationDate(array $data): ?Carbon
    {
        foreach (['ends_at', 'canceled_at', 'cancelled_at'] as $field) {
            if (empty($data[$field])) {
                continue;
            }

            try {
                $at = Carbon::parse($data[$field]);
            } catch (\Throwable) {
                continue;
            }

            if ($at->lte(now())) {
                return $at;
            }
        }

        return null;
    }

    /** Traduz o status do Spelt para o enum do produto. `null` = não veio → mantém o atual (ou INACTIVE se novo). */
    private function mapStatus(?string $spelt, ?SubscriptionStatus $current): SubscriptionStatus
    {
        return match ($spelt) {
            null => $current ?? SubscriptionStatus::INACTIVE,
            'active', 'trial' => SubscriptionStatus::ACTIVE,   // trial = ativo (gate é has_access)
            'past_due' => SubscriptionStatus::PAST_DUE,
            'canceled', 'cancelled' => SubscriptionStatus::CANCELLED,
            default => SubscriptionStatus::INACTIVE,           // expired, paused, pending_payment, inactive, desconhecido
        };
    }
}
