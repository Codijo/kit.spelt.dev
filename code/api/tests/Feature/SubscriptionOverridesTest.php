<?php

use App\Models\Core\Account\Account;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "Features & Limites" da assinatura no Spelt: o Seller customiza um teto para um cliente e a assinatura passa a
 * trazer `features[] {slug, value, source: subscription_override}` com o valor efetivo. O snapshot de entitlements
 * tem de sobrepor isso ao plano (achado de 2026-11-11, num produto do kit: o espelho dizia o teto do plano enquanto
 * o Spelt mostrava o customizado, dez vezes maior).
 */
beforeEach(function () {
    Http::fake([
        '*/api/seller/external/v1/plan/*' => Http::response(['data' => [
            'name' => 'Starter',
            'slug' => 'starter',
            'features' => [
                ['slug' => 'plan-feature-seat', 'value' => '3.00'],
                ['slug' => 'plan-feature-project', 'value' => '5.00'],
            ],
        ]]),
    ]);
});

function subscriptionWebhook(string $eventId, string $tenant, array $features): array
{
    return [
        'id' => $eventId,
        'event' => 'seller.subscription.updated',
        'data' => [
            'id' => random_int(1, 999_999), // o id da assinatura no Spelt é inteiro
            'customer_id' => $tenant,
            'plan_id' => (string) Str::ulid(),
            'status' => 'active',
            'has_access' => true,
            'features' => $features,
        ],
    ];
}

it('o limite customizado da assinatura sobrepõe o do plano', function () {
    $tenant = (string) Str::ulid();
    $account = Account::factory()->create(['spelt_tenant_id' => $tenant]);

    postWebhook(subscriptionWebhook('ovr_1', $tenant, [
        ['slug' => 'plan-feature-project', 'name' => 'Projetos', 'value' => '50.00', 'source' => 'subscription_override'],
    ]))->assertOk();

    expect($account->fresh()->subscription->entitlements)->toBe([
        'plan-feature-seat' => '3.00',
        'plan-feature-project' => '50.00',
    ]);
});

it('a customização desfeita no Spelt volta ao valor do plano', function () {
    $tenant = (string) Str::ulid();
    $account = Account::factory()->create(['spelt_tenant_id' => $tenant]);

    postWebhook(subscriptionWebhook('ovr_2', $tenant, [
        ['slug' => 'plan-feature-seat', 'value' => '30.00', 'source' => 'subscription_override'],
        ['slug' => 'plan-feature-project', 'value' => '50.00', 'source' => 'subscription_override'],
    ]))->assertOk();

    // O Seller desfez só o teto de assentos: a lista seguinte vem sem ele.
    postWebhook(subscriptionWebhook('ovr_3', $tenant, [
        ['slug' => 'plan-feature-project', 'value' => '50.00', 'source' => 'subscription_override'],
    ]))->assertOk();

    $entitlements = $account->fresh()->subscription->entitlements;

    expect($entitlements['plan-feature-seat'])->toBe('3.00')
        ->and($entitlements['plan-feature-project'])->toBe('50.00');
});

it('assinatura sem customização fica com o plano inteiro', function () {
    $tenant = (string) Str::ulid();
    $account = Account::factory()->create(['spelt_tenant_id' => $tenant]);

    postWebhook(subscriptionWebhook('ovr_4', $tenant, []))->assertOk();

    expect($account->fresh()->subscription->entitlements)->toBe([
        'plan-feature-seat' => '3.00',
        'plan-feature-project' => '5.00',
    ]);
});

it('o login por SSO não apaga o limite customizado: o payload do SSO não traz features', function () {
    $tenant = (string) Str::ulid();
    $account = Account::factory()->create(['spelt_tenant_id' => $tenant]);

    $webhook = subscriptionWebhook('ovr_sso', $tenant, [
        ['slug' => 'plan-feature-project', 'name' => 'Projetos', 'value' => '50.00', 'source' => 'subscription_override'],
    ]);
    postWebhook($webhook)->assertOk();

    // O SSO manda a MESMA assinatura só com id, plano, status e fim do período (SsoService do Spelt).
    Http::fake([
        '*/api/seller/external/v1/sso/validate*' => Http::response(['data' => [
            'tenant_id' => $tenant,
            'tenant_email' => 'joao@acme.com',
            'tenant_name' => 'Acme',
            'subscriptions' => [[
                'id' => $webhook['data']['id'], 'plan_id' => $webhook['data']['plan_id'],
                'plan_slug' => 'starter', 'status' => 'active',
            ]],
        ]]),
    ]);

    $this->postJson('/api/spelt/sso', ['token' => 'sso-123'])->assertStatus(201);

    expect($account->fresh()->subscription->entitlements)->toBe([
        'plan-feature-seat' => '3.00',
        'plan-feature-project' => '50.00',
    ]);
});
