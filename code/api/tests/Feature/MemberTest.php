<?php

use App\Enums\Status\Billing\SubscriptionStatus;
use App\Enums\Status\Core\UserStatus;
use App\Enums\Type\Core\UserRole;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\AccessLog;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Um usuário por pessoa, com o papel do membro no Spelt: Admin administra a conta, os demais operam.
 * O membro chega pelo `user` do SSO, pelos webhooks `seller.customer.user.*` e pelo spelt:members:reconcile.
 */
function memberPayload(string $tenantId, array $overrides = []): array
{
    return array_merge([
        'object' => 'user',
        'id' => (string) Str::ulid(),
        'customer_id' => $tenantId,
        'name' => 'Ana Souza',
        'email' => 'ana@acme.com',
        'role' => 'admin',
        'is_owner' => true,
        'status' => 'active',
    ], $overrides);
}

/** SSO do portal com o membro que entrou; devolve a resposta do produto. */
function ssoAs(string $tenantId, ?array $member, ?array $impersonation = null)
{
    // Fábrica nova a cada login: o Http::fake soma os stubs, e o primeiro que casa responderia sempre.
    Http::swap(new HttpFactory);
    Http::fake([
        '*/api/seller/external/v1/sso/validate*' => Http::response(['data' => [
            'tenant_id' => $tenantId,
            'tenant_email' => 'contato@acme.com',
            'tenant_name' => 'Acme',
            'subscriptions' => [['status' => 'active', 'has_access' => true, 'plan_slug' => 'pro']],
            'user' => $member,
            'impersonation' => $impersonation,
        ]]),
    ]);

    return test()->postJson('/api/spelt/sso', ['token' => 'sso-'.Str::random(8)]);
}

function memberAccount(): Account
{
    $account = Account::factory()->create(['spelt_tenant_id' => (string) Str::ulid()]);
    Subscription::create(['account_id' => $account->id, 'status' => SubscriptionStatus::ACTIVE, 'has_access' => true]);

    return $account;
}

// ── SSO ─────────────────────────────────────────────────────────────────────────────

it('dois membros da mesma conta entram como duas pessoas, cada uma com o seu papel e o seu registro de acesso', function () {
    $tenant = (string) Str::ulid();

    $ana = ssoAs($tenant, memberPayload($tenant))->assertCreated()->assertJsonPath('data.user.is_admin', true)->json('data.token');
    $bruno = ssoAs($tenant, memberPayload($tenant, ['name' => 'Bruno', 'email' => 'bruno@acme.com', 'role' => 'marketing', 'is_owner' => false]))
        ->assertCreated()
        ->assertJsonPath('data.user.role', 'marketing')
        ->assertJsonPath('data.user.is_admin', false)
        ->assertJsonPath('data.impersonation', null)
        ->json('data.token');

    $users = Account::where('spelt_tenant_id', $tenant)->sole()->users()->orderBy('email')->get();

    expect($users->pluck('email')->all())->toBe(['ana@acme.com', 'bruno@acme.com'])
        ->and($users->pluck('role')->all())->toBe([UserRole::ADMIN, UserRole::MARKETING])
        ->and($users->every(fn (User $u) => $u->spelt_user_id !== null))->toBeTrue();

    // Cada pessoa usa com o próprio token: duas linhas no registro de acesso, uma de cada uma.
    $this->withToken($ana)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.email', 'ana@acme.com');
    $this->app['auth']->forgetGuards();
    $this->withToken($bruno)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.email', 'bruno@acme.com');

    expect(AccessLog::orderBy('email')->pluck('email')->all())->toBe(['ana@acme.com', 'bruno@acme.com'])
        ->and(AccessLog::pluck('user_id')->unique()->count())->toBe(2);
});

it('o usuário antigo, com o e-mail da conta, é adotado pelo membro de mesmo e-mail', function () {
    $account = memberAccount();
    $legacy = User::factory()->create(['account_id' => $account->id, 'email' => 'ana@acme.com', 'spelt_user_id' => null]);
    $member = memberPayload($account->spelt_tenant_id);

    ssoAs($account->spelt_tenant_id, $member)->assertCreated()->assertJsonPath('data.user.id', $legacy->id);

    expect($legacy->fresh()->spelt_user_id)->toBe($member['id'])
        ->and($account->users()->count())->toBe(1);
});

it('sem `user` no payload, o SSO segue com o usuário da conta, como antes', function () {
    $tenant = (string) Str::ulid();

    ssoAs($tenant, null)->assertCreated();

    expect(Account::where('spelt_tenant_id', $tenant)->sole()->users()->sole()->email)->toBe('contato@acme.com');
});

it('membro inativo no Spelt não entra', function () {
    $tenant = (string) Str::ulid();

    ssoAs($tenant, memberPayload($tenant, ['status' => 'inactive']))->assertForbidden();

    expect(User::where('email', 'ana@acme.com')->sole()->tokens()->count())->toBe(0);
});

it('membro de outra conta no payload é recusado', function () {
    $tenant = (string) Str::ulid();

    ssoAs($tenant, memberPayload((string) Str::ulid()))->assertUnauthorized();

    expect(Account::where('spelt_tenant_id', $tenant)->exists())->toBeFalse();
});

it('sessão de suporte entra com o papel do membro e o registro de acesso grava quem do Spelt usou', function () {
    $tenant = (string) Str::ulid();
    $member = memberPayload($tenant, ['role' => 'support', 'is_owner' => false]);

    $token = ssoAs($tenant, $member, [
        'seller_user_id' => (string) Str::ulid(),
        'seller_user_name' => 'Otávio (suporte)',
        'seller_user_email' => 'suporte@spelt.com.br',
        'started_at' => now()->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.impersonation.seller_user_email', 'suporte@spelt.com.br')->json('data.token');

    $user = User::where('spelt_user_id', $member['id'])->sole();
    expect($user->last_login_at)->toBeNull() // não foi o membro quem entrou
        ->and($user->tokens()->sole()->name)->toBe('spelt-support');

    $this->withToken($token)->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.user.role', 'support')
        ->assertJsonPath('data.user.is_admin', false)
        ->assertJsonPath('data.impersonation.name', 'Otávio (suporte)')
        ->assertJsonPath('data.impersonation.email', 'suporte@spelt.com.br');

    $log = AccessLog::sole();
    expect($log->email)->toBe('ana@acme.com')
        ->and($log->impersonator_email)->toBe('suporte@spelt.com.br')
        ->and($log->impersonator_spelt_user_id)->not->toBeNull();
});

it('o uso do membro e o da sessão de suporte no lugar dele ficam em linhas separadas', function () {
    $tenant = (string) Str::ulid();
    $member = memberPayload($tenant);

    $own = ssoAs($tenant, $member)->assertCreated()->json('data.token');
    $support = ssoAs($tenant, $member, ['seller_user_id' => (string) Str::ulid(), 'seller_user_name' => 'Suporte', 'seller_user_email' => 'suporte@spelt.com.br'])
        ->assertCreated()->json('data.token');

    $this->withToken($own)->getJson('/api/me')->assertOk()->assertJsonPath('data.impersonation', null);
    $this->app['auth']->forgetGuards();
    $this->withToken($support)->getJson('/api/me')->assertOk();

    expect(AccessLog::orderBy('impersonator_email')->pluck('impersonator_email')->all())->toBe(['', 'suporte@spelt.com.br'])
        ->and(AccessLog::pluck('user_id')->unique()->count())->toBe(1);

    // A consulta pelo e-mail de quem deu o suporte acha a linha da sessão dele.
    $this->artisan('account:access-log', ['--email' => 'suporte@spelt.com.br'])
        ->expectsOutputToContain('1 registro(s).')
        ->assertSuccessful();
});

// ── Papel ───────────────────────────────────────────────────────────────────────────

it('quem opera não abre o portal da assinatura, mas usa o produto', function () {
    $account = memberAccount();
    $this->actingAs(User::factory()->role(UserRole::MARKETING)->create(['account_id' => $account->id]), 'api');

    $this->postJson('/api/spelt/portal-link')->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'administrador'));

    // Não é barrado pelo papel: chega à validação.
    $this->postJson('/api/export/exports', [])->assertStatus(422);

    $this->getJson('/api/me')->assertOk()->assertJsonPath('data.user.role', 'marketing')->assertJsonPath('data.user.is_admin', false);
});

it('papel desconhecido ou ausente opera, nunca administra', function () {
    $tenant = (string) Str::ulid();

    ssoAs($tenant, memberPayload($tenant, ['role' => 'auditor', 'is_owner' => false]))->assertCreated()->assertJsonPath('data.user.role', null);
    $user = User::where('email', 'ana@acme.com')->sole();

    expect($user->role)->toBeNull()->and($user->isAdmin())->toBeFalse()
        ->and(User::factory()->role(null)->make()->isAdmin())->toBeFalse();
});

// ── Webhooks de membro ──────────────────────────────────────────────────────────────

it('trocar o papel no Spelt muda o papel aqui', function () {
    $account = memberAccount();
    $member = memberPayload($account->spelt_tenant_id, ['role' => 'admin', 'is_owner' => false]);
    postWebhook(['id' => 'evt_c', 'event' => 'seller.customer.user.created', 'data' => $member])->assertOk();

    postWebhook(['id' => 'evt_u', 'event' => 'seller.customer.user.updated', 'data' => ['role' => 'financial'] + $member])->assertOk();

    expect(User::where('spelt_user_id', $member['id'])->sole()->role)->toBe(UserRole::FINANCIAL);
});

it('membro removido no Spelt fica inativo, o token antigo para de valer e ele não entra de novo', function () {
    $account = memberAccount();
    $member = memberPayload($account->spelt_tenant_id);
    $token = ssoAs($account->spelt_tenant_id, $member)->assertCreated()->json('data.token');
    $user = User::where('spelt_user_id', $member['id'])->sole();
    expect($user->tokens()->count())->toBe(1);

    postWebhook(['id' => 'evt_r', 'event' => 'seller.customer.user.removed', 'data' => $member])->assertOk();

    expect($user->fresh()->status)->toBe(UserStatus::INACTIVE)
        ->and($user->tokens()->count())->toBe(0);

    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();

    // O Spelt deixa de emitir SSO para quem saiu; se um payload com ele chegar como inativo, não entra.
    ssoAs($account->spelt_tenant_id, ['status' => 'inactive'] + $member)->assertForbidden();
    expect($user->tokens()->count())->toBe(0);
});

it('membro de cliente que o produto não conhece é ignorado, sem criar conta', function () {
    $tenant = (string) Str::ulid();

    postWebhook(['id' => 'evt_x', 'event' => 'seller.customer.user.created', 'data' => memberPayload($tenant)])->assertOk();

    expect(Account::where('spelt_tenant_id', $tenant)->exists())->toBeFalse()
        ->and(User::count())->toBe(0);
});

it('webhook de conta não cria usuário: o e-mail dele é o da conta, não o de uma pessoa', function () {
    $tenant = (string) Str::ulid();

    postWebhook(['id' => 'evt_cc', 'event' => 'seller.customer.created', 'data' => ['id' => $tenant, 'name' => 'Acme', 'email' => 'contato@acme.com']])->assertOk();

    expect(Account::where('spelt_tenant_id', $tenant)->exists())->toBeTrue()
        ->and(User::count())->toBe(0);
});

// ── Conferência ─────────────────────────────────────────────────────────────────────

it('a conferência desativa quem saiu do Spelt e o usuário antigo que ninguém adotou', function () {
    $account = memberAccount();
    $ana = memberPayload($account->spelt_tenant_id);
    $bruno = memberPayload($account->spelt_tenant_id, ['email' => 'bruno@acme.com', 'role' => 'support', 'is_owner' => false]);

    ssoAs($account->spelt_tenant_id, $ana)->assertCreated();
    ssoAs($account->spelt_tenant_id, $bruno)->assertCreated();
    $legacy = User::factory()->create(['account_id' => $account->id, 'email' => 'contato@acme.com', 'spelt_user_id' => null]);
    $legacy->createToken('spelt-sso');

    // Bruno saiu e o evento se perdeu; a lista do Spelt só tem a Ana.
    Http::fake(["*/customer/{$account->spelt_tenant_id}/user*" => Http::response(['data' => ['current_page' => 1, 'last_page' => 1, 'data' => [$ana]]])]);

    $this->artisan('spelt:members:reconcile')->assertSuccessful();

    $statuses = $account->users()->orderBy('email')->pluck('status', 'email')->map->value->all();
    expect($statuses)->toBe(['ana@acme.com' => 'active', 'bruno@acme.com' => 'inactive', 'contato@acme.com' => 'inactive'])
        ->and($legacy->tokens()->count())->toBe(0);
});

it('a conferência junta as páginas da lista de membros', function () {
    $account = memberAccount();
    $tenant = $account->spelt_tenant_id;
    $ana = memberPayload($tenant);
    $bruno = memberPayload($tenant, ['email' => 'bruno@acme.com', 'role' => 'support', 'is_owner' => false]);
    User::factory()->create(['account_id' => $account->id, 'email' => 'ana@acme.com', 'spelt_user_id' => $ana['id']]);
    User::factory()->create(['account_id' => $account->id, 'email' => 'bruno@acme.com', 'spelt_user_id' => $bruno['id']]);

    Http::fake([
        "*/customer/{$tenant}/user?per_page=100&page=1" => Http::response(['data' => ['current_page' => 1, 'last_page' => 2, 'data' => [$ana]]]),
        "*/customer/{$tenant}/user?per_page=100&page=2" => Http::response(['data' => ['current_page' => 2, 'last_page' => 2, 'data' => [$bruno]]]),
    ]);

    $this->artisan('spelt:members:reconcile', ['--account' => $account->id])->assertSuccessful();

    expect($account->users()->where('status', UserStatus::ACTIVE)->count())->toBe(2);
});

it('sem resposta do Spelt, a conferência não desativa ninguém', function () {
    $account = memberAccount();
    $user = User::factory()->create(['account_id' => $account->id]);

    Http::fake(['*' => Http::response([], 503)]);

    $this->artisan('spelt:members:reconcile')->assertSuccessful();

    expect($user->fresh()->isActive())->toBeTrue();
});

it('a conferência de membros roda de hora em hora', function () {
    $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command, 'spelt:members:reconcile'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('20 * * * *');
});
