<?php

use App\Models\Core\Account\Account;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('troca token SSO por sessão local do produto', function () {
    $tenant = (string) Str::ulid();

    config(['services.spelt.api_key' => 'splt_live_chave_do_produto']);

    Http::fake([
        '*/api/seller/external/v1/sso/validate*' => Http::response(['data' => [
            'tenant_id' => $tenant,
            'tenant_email' => 'joao@acme.com',
            'tenant_name' => 'Acme',
            'subscriptions' => [['status' => 'active', 'plan_name' => 'Pro', 'plan_slug' => 'pro']],
        ]]),
    ]);

    $res = $this->postJson('/api/spelt/sso', ['token' => 'sso-123'])
        ->assertStatus(201)
        ->assertJsonPath('data.account.name', 'Acme')
        ->assertJsonPath('data.has_access', true);

    expect(Account::where('spelt_tenant_id', $tenant)->exists())->toBeTrue()
        ->and($res->json('data.token'))->not->toBeEmpty();

    // A validação vai com a API Key: é ela que faz o Spelt recusar token emitido pela Loja de outro Seller.
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/seller/external/v1/sso/validate')
        && $request->hasHeader('Authorization', 'Bearer splt_live_chave_do_produto'));
});

it('rejeita token SSO inválido (401)', function () {
    Http::fake(['*/api/seller/external/v1/sso/validate*' => Http::response([], 404)]);

    $this->postJson('/api/spelt/sso', ['token' => 'ruim'])->assertStatus(401);
});

it('Spelt fora do ar ou chave recusada não vira "token inválido": responde 503', function (int $status) {
    Http::fake(['*/api/seller/external/v1/sso/validate*' => Http::response(['message' => 'erro'], $status)]);

    $this->postJson('/api/spelt/sso', ['token' => 'sso-123'])
        ->assertStatus(503)
        ->assertJsonPath('message', 'Não foi possível validar seu acesso agora. Tente de novo em instantes.');

    expect(Account::count())->toBe(0);
})->with([401, 403, 500, 503]);

it('falha de rede na validação do SSO também responde 503', function () {
    Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));

    $this->postJson('/api/spelt/sso', ['token' => 'sso-123'])->assertStatus(503);
});
