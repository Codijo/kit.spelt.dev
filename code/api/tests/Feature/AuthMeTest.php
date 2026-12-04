<?php

use App\Enums\Status\Billing\SubscriptionStatus;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use Illuminate\Support\Facades\Http;

it('/me devolve conta, assinatura, entitlements e saldo', function () {
    $account = Account::factory()->create(['name' => 'Acme']);

    Subscription::create([
        'account_id' => $account->id,
        'status' => SubscriptionStatus::ACTIVE,
        'has_access' => true,
        'entitlements' => ['seats' => 5],
    ]);

    $user = User::factory()->create(['account_id' => $account->id]);

    $this->actingAs($user, 'api');

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.account.name', 'Acme')
        ->assertJsonPath('data.has_access', true)
        ->assertJsonPath('data.entitlements.seats', 5)
        ->assertJsonPath('data.credit_balance', 0)
        ->assertJsonPath('data.can_consume', true);
});

it('/me separa o saldo a mostrar da permissão de consumir: pós-pago negativo segue podendo', function () {
    Http::fake(['*/balance' => Http::response(['data' => [
        'net_available' => -40, 'can_consume' => true, 'overage' => ['unit_price' => 0.05, 'block_size' => 1], 'credit_limit' => 1000,
    ]])]);

    $account = Account::factory()->create(['spelt_tenant_id' => '01M1P7WFZGF0E570YSHYJ7376A']);
    $this->actingAs(User::factory()->create(['account_id' => $account->id]), 'api');

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.credit_balance', -40)
        ->assertJsonPath('data.can_consume', true)
        ->assertJsonPath('data.credit_overage', true);
});

it('/me avisa que a conta não pode consumir quando o Spelt recusa', function () {
    Http::fake(['*/balance' => Http::response(['data' => ['net_available' => 0, 'can_consume' => false, 'overage' => null]])]);

    $account = Account::factory()->create(['spelt_tenant_id' => '01M1P7WFZGF0E570YSHYJ7376B']);
    $this->actingAs(User::factory()->create(['account_id' => $account->id]), 'api');

    $this->getJson('/api/me')->assertOk()
        ->assertJsonPath('data.can_consume', false)
        ->assertJsonPath('data.credit_overage', false);
});

it('/me exige autenticação', function () {
    $this->getJson('/api/me')->assertUnauthorized();
});

it('sem token e sem pedir JSON, a resposta ainda é 401 em JSON, não um redirect para um login que não existe', function () {
    // Regressão de 2026-11-07: curl e monitores sem `Accept: application/json` recebiam 500, porque o
    // Laravel tentava redirecionar o visitante anônimo para a rota `login`. Ver bootstrap/app.php.
    $this->get('/api/me')
        ->assertUnauthorized()
        ->assertHeader('content-type', 'application/json')
        ->assertJsonPath('message', 'Unauthenticated.');
});

it('validação em api/* responde 422 em JSON mesmo sem pedir JSON', function () {
    // Sem o shouldRenderJsonWhen, a ValidationException de um POST sem `Accept: application/json`
    // virava 302 de volta à página anterior. A exportação é a única rota do kit com `validate()`.
    $account = Account::factory()->create();
    Subscription::create(['account_id' => $account->id, 'status' => SubscriptionStatus::ACTIVE, 'has_access' => true]);
    $this->actingAs(User::factory()->create(['account_id' => $account->id]), 'api');

    $this->post('/api/export/exports', [])
        ->assertStatus(422)
        ->assertHeader('content-type', 'application/json')
        ->assertJsonValidationErrors(['type', 'format']);
});
