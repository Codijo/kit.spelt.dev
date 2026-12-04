<?php

use App\Enums\Status\Billing\SubscriptionStatus;
use App\Models\Core\Account\Account;
use App\Services\Spelt\SubscriptionSync;
use App\Services\Spelt\WebhookProcessor;
use Illuminate\Support\Facades\Http;

/**
 * Qual assinatura vale quando a conta tem mais de uma, e quando o cancelamento passou a valer.
 *
 * A loja do Spelt deixa a conta ter a assinatura gratuita e uma paga ao mesmo tempo, e o rebaixamento por
 * inadimplência cancela a paga e cria a gratuita. O espelho fica com a que vale mais e não perde o acesso de quem
 * paga por causa de um webhook do plano gratuito paralelo (achado na Fábrica de Lead, 2026-11-28).
 */
beforeEach(function () {
    Http::fake([
        '*/api/seller/external/v1/plan/plan_free' => Http::response(['data' => [
            'name' => 'Gratuito', 'slug' => 'free',
            'features' => [['slug' => 'plan-feature-project', 'value' => '1.00']],
        ]]),
        '*/api/seller/external/v1/plan/plan_starter' => Http::response(['data' => [
            'name' => 'Starter', 'slug' => 'starter',
            'features' => [['slug' => 'plan-feature-project', 'value' => '3.00']],
        ]]),
    ]);
});

/** Payload de assinatura como o SubscriptionDTO do Spelt o manda (preço em `final_price`). */
function choicePayload(int $id, string $plan, string $status = 'active', ?bool $access = null, array $extra = []): array
{
    return [
        'id' => $id,
        'plan_id' => "plan_{$plan}",
        'plan_slug' => $plan,
        'status' => $status,
        'has_access' => $access ?? in_array($status, SubscriptionSync::LIVE_STATUSES, true),
        'final_price' => $plan === 'free' ? 0 : 497,
    ] + $extra;
}

function choiceEvent(Account $account, string $event, array $data): void
{
    app(WebhookProcessor::class)->handle("seller.subscription.{$event}", ['customer_id' => $account->spelt_tenant_id] + $data);
}

// ── 1 · pick(): a viva mais cara ──────────────────────────────────────────

it('pick escolhe a assinatura viva mais cara; empate, a mais nova; sem viva, a primeira', function () {
    $free = choicePayload(1, 'free');
    $starter = choicePayload(2, 'starter');
    $cancelled = choicePayload(3, 'starter', 'canceled');

    expect(SubscriptionSync::pick([$free, $starter])['id'])->toBe(2)
        ->and(SubscriptionSync::pick([$starter, $free])['id'])->toBe(2)
        ->and(SubscriptionSync::pick([$cancelled, $free])['id'])->toBe(1)
        ->and(SubscriptionSync::pick([$free, choicePayload(4, 'free')])['id'])->toBe(4)
        ->and(SubscriptionSync::pick([$cancelled])['id'])->toBe(3)
        ->and(SubscriptionSync::pick([]))->toBeNull();
});

it('pick não escolhe a assinatura em atraso sem acesso só porque veio primeiro', function () {
    $blocked = choicePayload(1, 'starter', 'active', false);
    $free = choicePayload(2, 'free');

    expect(SubscriptionSync::pick([$blocked, $free])['id'])->toBe(2);
});

// ── 2 · O webhook do gratuito paralelo não mexe em quem paga ───────────────

it('a renovação do gratuito paralelo não troca o plano pago no espelho', function () {
    $account = Account::factory()->create();
    choiceEvent($account, 'created', choicePayload(2, 'starter'));

    choiceEvent($account, 'renewed', choicePayload(1, 'free'));

    $sub = $account->subscription->fresh();
    expect($sub->spelt_subscription_id)->toEqual(2)
        ->and($sub->plan_slug)->toBe('starter')
        ->and($sub->entitlements['plan-feature-project'])->toBe('3.00');
});

it('cancelar o gratuito paralelo não corta o acesso de quem paga', function () {
    $account = Account::factory()->create();
    choiceEvent($account, 'created', choicePayload(2, 'starter'));

    choiceEvent($account, 'cancelled', choicePayload(1, 'free', 'canceled'));

    $sub = $account->subscription->fresh();
    expect($sub->hasAccess())->toBeTrue()
        ->and($sub->status)->toBe(SubscriptionStatus::ACTIVE)
        ->and($sub->cancelled_at)->toBeNull()
        ->and($sub->spelt_subscription_id)->toEqual(2);
});

it('o pagante que entra pelo checkout sobe do gratuito para o pago', function () {
    $account = Account::factory()->create();
    choiceEvent($account, 'created', choicePayload(1, 'free'));
    expect($account->subscription->fresh()->plan_slug)->toBe('free');

    choiceEvent($account, 'created', choicePayload(2, 'starter'));

    $sub = $account->subscription->fresh();
    expect($sub->spelt_subscription_id)->toEqual(2)
        ->and($sub->plan_slug)->toBe('starter')
        ->and($sub->entitlements['plan-feature-project'])->toBe('3.00');
});

it('sem preço nos dois lados, o payload vivo de outra assinatura vale', function () {
    $account = Account::factory()->create();
    choiceEvent($account, 'created', ['id' => 2, 'plan_id' => 'plan_starter', 'status' => 'active', 'has_access' => true]);

    choiceEvent($account, 'renewed', ['id' => 1, 'plan_id' => 'plan_free', 'status' => 'active', 'has_access' => true]);

    expect($account->subscription->fresh()->spelt_subscription_id)->toEqual(1);
});

it('a paga cancelada por inadimplência e a gratuita criada em seguida deixam a conta viva', function () {
    $account = Account::factory()->create();
    choiceEvent($account, 'created', choicePayload(2, 'starter'));

    choiceEvent($account, 'cancelled', choicePayload(2, 'starter', 'canceled', false, [
        'ends_at' => now()->subMinute()->toIso8601String(),
    ]));
    $sub = $account->subscription->fresh();
    expect($sub->hasAccess())->toBeFalse()
        ->and($sub->cancelled_at)->not->toBeNull();

    choiceEvent($account, 'created', choicePayload(3, 'free'));

    $sub = $account->subscription->fresh();
    expect($sub->hasAccess())->toBeTrue()
        ->and($sub->spelt_subscription_id)->toEqual(3)
        ->and($sub->plan_slug)->toBe('free')
        ->and($sub->entitlements['plan-feature-project'])->toBe('1.00')
        ->and($sub->cancelled_at)->toBeNull();
});

// ── 3 · A data do cancelamento ────────────────────────────────────────────

it('subscription.cancelled grava quando o cancelamento valeu, e não quando foi pedido', function () {
    $account = Account::factory()->create();

    choiceEvent($account, 'cancelled', [
        'id' => 1, 'status' => 'canceled', 'has_access' => false,
        'canceled_at' => '2026-10-01T10:00:00+00:00', 'ends_at' => '2026-10-15T00:00:00+00:00',
    ]);

    expect($account->subscription->fresh()->cancelled_at->toDateString())->toBe('2026-10-15');
});

it('sem data no payload, vale o momento da transição; reaplicar o mesmo estado não empurra o prazo', function () {
    $this->freezeTime();
    $account = Account::factory()->create();

    choiceEvent($account, 'expired', ['id' => 1, 'status' => 'expired', 'has_access' => false]);
    $first = $account->subscription->fresh()->cancelled_at;

    $this->travel(3)->days();
    choiceEvent($account, 'expired', ['id' => 1, 'status' => 'expired', 'has_access' => false]);

    expect($first->toDateTimeString())->toBe(now()->subDays(3)->toDateTimeString())
        ->and($account->subscription->fresh()->cancelled_at->toDateTimeString())->toBe($first->toDateTimeString());
});

it('cancelamento agendado não grava: o acesso segue até o fim do período', function () {
    $account = Account::factory()->create();

    choiceEvent($account, 'cancellation_scheduled', [
        'id' => 1, 'status' => 'active', 'has_access' => true, 'cancel_at_period_end' => true,
        'canceled_at' => now()->toIso8601String(), 'ends_at' => now()->addDays(20)->toIso8601String(),
    ]);

    expect($account->subscription->fresh()->cancelled_at)->toBeNull();
});

it('reativar depois do cancelamento limpa a data', function () {
    $account = Account::factory()->create();

    choiceEvent($account, 'cancelled', ['id' => 1, 'status' => 'canceled', 'has_access' => false]);
    choiceEvent($account, 'activated', ['id' => 1, 'status' => 'active', 'has_access' => true]);

    expect($account->subscription->fresh())
        ->cancelled_at->toBeNull()
        ->status->toBe(SubscriptionStatus::ACTIVE);
});
