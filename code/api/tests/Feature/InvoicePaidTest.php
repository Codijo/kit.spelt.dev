<?php

use App\Enums\Status\Billing\SubscriptionStatus;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * `seller.invoice.paid` relê a assinatura no Spelt e aplica pelo SubscriptionSync: quem decide o acesso é o Spelt,
 * não o fato de uma fatura da conta ter sido paga.
 */
function paidAccount(bool $hasAccess, SubscriptionStatus $status): Account
{
    $account = Account::factory()->create(['spelt_tenant_id' => (string) Str::ulid()]);
    Subscription::create(['account_id' => $account->id, 'status' => $status, 'has_access' => $hasAccess]);

    return $account;
}

function speltSubscriptions(Account $account, ?array $subscriptions): void
{
    Http::fake(["*/customer/{$account->spelt_tenant_id}/subscription*" => $subscriptions === null
        ? Http::response([], 503)
        : Http::response(['data' => ['data' => $subscriptions]])]);
}

it('conta cancelada que paga um avulso continua sem acesso quando o Spelt diz que não tem', function () {
    $account = paidAccount(false, SubscriptionStatus::CANCELLED);
    speltSubscriptions($account, [['id' => 7, 'status' => 'cancelled', 'has_access' => false]]);

    postWebhook(['id' => 'evt_avulso', 'event' => 'seller.invoice.paid', 'data' => ['customer_id' => $account->spelt_tenant_id]])->assertOk();

    expect($account->fresh()->hasAccess())->toBeFalse();
});

it('a primeira fatura paga libera na hora, sem esperar o subscription.activated', function () {
    $account = paidAccount(false, SubscriptionStatus::INACTIVE);
    speltSubscriptions($account, [['id' => 7, 'status' => 'active', 'has_access' => true, 'plan_slug' => 'pro']]);

    postWebhook(['id' => 'evt_primeira', 'event' => 'seller.invoice.paid', 'data' => ['customer_id' => $account->spelt_tenant_id]])->assertOk();

    expect($account->fresh()->hasAccess())->toBeTrue()
        ->and($account->subscription->fresh()->status)->toBe(SubscriptionStatus::ACTIVE);
});

it('sem resposta do Spelt, a fatura paga não muda o acesso', function () {
    $account = paidAccount(false, SubscriptionStatus::CANCELLED);
    speltSubscriptions($account, null);

    postWebhook(['id' => 'evt_sem_spelt', 'event' => 'seller.invoice.paid', 'data' => ['customer_id' => $account->spelt_tenant_id]])->assertOk();

    expect($account->fresh()->hasAccess())->toBeFalse();
});
