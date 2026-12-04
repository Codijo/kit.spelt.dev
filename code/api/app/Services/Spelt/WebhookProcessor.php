<?php

namespace App\Services\Spelt;

use App\Enums\Status\Core\AccountStatus;
use App\Models\Core\Account\Account;
use App\Services\Billing\CreditService;
use App\Services\Core\Account\AccountService;
use App\Services\Core\Account\MemberSync;

/**
 * Roteia um evento de webhook do Spelt para a ação de domínio. Roda dentro do
 * ProcessWebhookJob (já assíncrono) — provisioner é chamado direto; a implementação
 * do produto enfileira trabalho pesado se precisar. Spec §8.2.
 *
 * Todos os eventos `seller.subscription.*` refletem o estado AUTORITATIVO (status +
 * has_access do DTO) via [[SubscriptionSync]] — a mesma peça usada pelo SSO e pelo
 * reconcile. Assim webhook perdido/fora de ordem é curado pela conciliação sem divergir.
 */
class WebhookProcessor
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly CreditService $credits,
        private readonly \App\Contracts\ProductProvisioner $provisioner,
        private readonly SubscriptionSync $subscriptions,
        private readonly SpeltClient $spelt,
        private readonly MemberSync $members,
    ) {}

    public function handle(string $event, array $data): void
    {
        match ($event) {
            'seller.customer.created',
            'seller.customer.activated'          => $this->customerUpserted($data),
            'seller.customer.suspended'          => $this->accountStatus($data, AccountStatus::SUSPENDED),
            'seller.customer.cancelled'          => $this->customerCancelled($data),
            'seller.customer.updated'            => $this->customerUpdated($data),

            // Membros da conta do cliente: um usuário por pessoa, com o papel do Spelt (MemberSync).
            'seller.customer.user.created',
            'seller.customer.user.updated'       => $this->memberUpserted($data),
            'seller.customer.user.removed'       => $this->memberRemoved($data),

            // Estado da assinatura sempre pelo SubscriptionSync (status + has_access autoritativos).
            'seller.subscription.created',
            'seller.subscription.activated',
            'seller.subscription.updated',
            'seller.subscription.upgraded',
            'seller.subscription.downgraded',
            'seller.subscription.cancellation_scheduled',
            'seller.subscription.cancelled',
            'seller.subscription.renewed',
            'seller.subscription.expired',
            'seller.subscription.trial_ended',
            'seller.subscription.payment_failed',
            'seller.subscription.access_blocked',
            'seller.subscription.access_restored' => $this->syncSubscription($data),

            'seller.invoice.paid'                => $this->invoicePaid($data),

            'seller.credit.granted'              => $this->creditGranted($data),
            'seller.credit.expired'              => $this->creditExpired($data),

            default => null, // eventos não relevantes ao produto são ignorados
        };
    }

    // === customer ===

    private function customerUpserted(array $data): void
    {
        $account = $this->accounts->upsertFromWebhook($data);
        $this->provisioner->provision($account);
    }

    /**
     * Conta suspensa: além do status, as sessões abertas caem. O gate (`spelt.access`) fecha as rotas do produto
     * pelo `has_access`, mas o token seguia autenticando o que fica fora dele (`/me`, portal) até vencer. Quem
     * voltar a ter acesso entra de novo pelo SSO. Mesma decisão da iPORTO (2026-11-18).
     */
    private function accountStatus(array $data, AccountStatus $status): void
    {
        if ($account = $this->account($data)) {
            $account->update(['status' => $status]);
            $this->accounts->revokeSessions($account);
        }
    }

    private function customerCancelled(array $data): void
    {
        $account = $this->account($data);
        if (! $account) {
            return;
        }
        $account->update(['status' => AccountStatus::CANCELLED]);
        $this->accounts->revokeSessions($account);
        $this->provisioner->teardown($account);
    }

    /**
     * Cadastro alterado no Spelt: a conta acompanha o nome. Conta que ainda não existe aqui é ignorada — ela nasce
     * pelo `customer.created`/SSO, já com o nome atual, e o `spelt:reconcile` cura o que se perder.
     */
    private function customerUpdated(array $data): void
    {
        $account = $this->account($data);
        $name = $data['name'] ?? null;

        if ($account && $name && $account->name !== $name) {
            $account->update(['name' => $name]);
        }
    }

    // === membros ===

    /** Só conta que o produto conhece: o Seller recebe os membros de todos os clientes dele, de qualquer produto. */
    private function memberUpserted(array $data): void
    {
        if (($account = $this->account($data)) && ! empty($data['id'])) {
            $this->members->apply($account, $data);
        }
    }

    private function memberRemoved(array $data): void
    {
        if (($account = $this->account($data)) && ! empty($data['id'])) {
            $this->members->remove($account, (string) $data['id']);
        }
    }

    // === subscription ===

    /** Reflete o estado autoritativo da assinatura no mirror (cria a conta se necessário). */
    private function syncSubscription(array $data): void
    {
        $this->subscriptions->apply($this->accountOrCreate($data), $data);
    }

    /**
     * Fatura paga: relê a assinatura no Spelt e aplica pelo SubscriptionSync, como o SSO e o reconcile. Não decide
     * acesso: antes, qualquer fatura paga da conta (avulso, multa, fatura antiga) religava uma conta cancelada ou em
     * revisão de estorno até o reconcile seguinte (achado na Fábrica de Lead, 2026-11-09).
     *
     * A releitura cobre o motivo do atalho antigo: a primeira fatura paga libera na hora, sem esperar o
     * `subscription.activated`, porque o Spelt já responde `has_access = true`. Sem resposta do Spelt, nada muda e o
     * spelt:reconcile corrige depois.
     */
    private function invoicePaid(array $data): void
    {
        $account = $this->account($data);

        if (! $account?->spelt_tenant_id) {
            return;
        }

        $subscriptions = $this->spelt->getCustomerSubscriptions($account->spelt_tenant_id);

        if ($chosen = SubscriptionSync::pick($subscriptions ?? [])) {
            $this->subscriptions->apply($account, $chosen);
        }
    }

    // === credit ===

    private function creditGranted(array $data): void
    {
        // accountOrCreate (não account): a entrega do `credit.granted` costuma CHEGAR ANTES do
        // `customer.created` (ordem não garantida). Com account() a concessão era pulada e o
        // event-id ficava PROCESSED, então nem o reenvio recuperava. Criando a conta placeholder,
        // o crédito sempre pousa; o nome real é enriquecido quando o customer/SSO chega.
        $account = $this->accountOrCreate($data);

        $this->credits->grant($account, $this->creditAmount($data, 'quantity_granted'), $this->creditRef($data), ['event' => 'granted']);

        // A leitura seguinte do saldo não pode ser a de antes da concessão.
        CreditService::forgetBalance($account);
    }

    private function creditExpired(array $data): void
    {
        $account = $this->accountOrCreate($data);

        // `quantity_remaining` é verdadeiro porque o consumo é reportado (CreditUsageReporter).
        $this->credits->expire($account, $this->creditAmount($data, 'quantity_remaining'), $this->creditRef($data), ['event' => 'expired']);

        CreditService::forgetBalance($account);
    }

    // === helpers ===

    private function account(array $data): ?Account
    {
        $id = $this->customerId($data);

        return $id ? Account::where('spelt_tenant_id', $id)->first() : null;
    }

    private function accountOrCreate(array $data): Account
    {
        return $this->accounts->ensure(
            $this->customerId($data),
            $data['customer_name'] ?? $data['name'] ?? $data['customer_email'] ?? $data['email'] ?? null,
        );
    }

    /**
     * ID do customer no payload. O CustomerDTO expõe o customer como `id`; os demais DTOs
     * (subscription/invoice/credit) trazem `customer_id` (e um `id` próprio) — por isso a ordem.
     */
    private function customerId(array $data): ?string
    {
        return $data['customer_id'] ?? $data['id'] ?? null;
    }

    /** Quantidade do crédito. CreditDTO usa quantity_granted/remaining; aceita `amount` legado. */
    private function creditAmount(array $data, string $preferred): int
    {
        return (int) ($data[$preferred] ?? $data['amount'] ?? 0);
    }

    /** Referência do lote de crédito (idempotência do ledger). CreditDTO expõe como `id`. */
    private function creditRef(array $data): ?string
    {
        $ref = $data['id'] ?? $data['credit_id'] ?? null;

        return $ref !== null ? (string) $ref : null;
    }
}
