<?php

/**
 * `spelt:catalog:sync` contra um Spelt fake em memória (estado + paginação como a External API v1).
 *
 * O caso que importa é o da segunda execução: cada vínculo de feature gravado notifica o plano no
 * Spelt (`seller.plan.updated`), então rodar o sync sem nada mudado não pode fazer escrita nenhuma.
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Spelt fake: guarda o catálogo do Seller e registra cada escrita. */
function catalogSpelt(): object
{
    $spelt = new class
    {
        /** @var array<string, array<string, array>> recurso => id => item */
        public array $items = ['plan-category' => [], 'credit-type' => [], 'plan-feature' => [], 'plan' => []];

        /** @var array<string, array<string, array>> planId => featureId => pivot */
        public array $links = [];

        /** @var array<string, array<int, array>> planId => grants */
        public array $grants = [];

        /** @var array<int, string> */
        public array $writes = [];

        public function seed(string $resource, array $item): array
        {
            $item = ['id' => (string) Str::ulid(), 'status' => 'active'] + $item;

            return $this->items[$resource][$item['id']] = $item;
        }

        public function bySlug(string $resource, string $slug): ?array
        {
            return collect($this->items[$resource])->firstWhere('slug', $slug);
        }

        public function link(string $planSlug, string $featureSlug): ?array
        {
            return $this->links[$this->bySlug('plan', $planSlug)['id']][$this->bySlug('plan-feature', $featureSlug)['id']] ?? null;
        }

        public function handle(Request $request)
        {
            $path = Str::after(parse_url($request->url(), PHP_URL_PATH), '/api/seller/external/v1/');
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $body = $request->data();

            if ($request->method() !== 'GET') {
                $this->writes[] = $request->method().' '.$path;
            }

            if (preg_match('#^plan/([^/]+)/feature$#', $path, $m)) {
                return $request->method() === 'GET'
                    ? Http::response(['data' => collect($this->links[$m[1]] ?? [])->map(fn ($pivot, $featureId) => [
                        'plan_feature_id' => $featureId,
                        'slug' => $this->items['plan-feature'][$featureId]['slug'],
                        'custom_value' => $pivot['custom_value'],
                        'status' => $pivot['status'],
                    ])->values()->all()])
                    : Http::response(['data' => $this->links[$m[1]][$body['plan_feature_id']] = [
                        'custom_value' => $body['custom_value'],
                        'status' => $body['status'] ?? 'active',
                    ]]);
            }

            if (preg_match('#^plan/([^/]+)/credit-grant$#', $path, $m)) {
                if ($request->method() === 'GET') {
                    return Http::response(['data' => array_values($this->grants[$m[1]] ?? [])]);
                }

                // Mesmo upsert do Spelt: o que não vem volta ao padrão.
                $grant = ['quantity' => $body['quantity'], 'expiry_days' => $body['expiry_days'] ?? 0, 'status' => $body['status'] ?? 'active']
                    + array_intersect_key($body, array_flip(['trial_mode', 'trial_value']))
                    + ($this->grants[$m[1]][$body['credit_type_id']] ?? [])
                    + ['credit_type_id' => $body['credit_type_id'], 'trial_mode' => 'none', 'trial_value' => null];

                return Http::response(['data' => $this->grants[$m[1]][$body['credit_type_id']] = $grant]);
            }

            if (preg_match('#^([a-z-]+)/([^/]+)$#', $path, $m) && $request->method() === 'PUT') {
                $this->items[$m[1]][$m[2]] = array_merge($this->items[$m[1]][$m[2]], $body);

                return Http::response(['data' => $this->items[$m[1]][$m[2]]]);
            }

            if ($request->method() === 'POST') {
                return Http::response(['data' => $this->seed($path, $body)], 201);
            }

            $perPage = (int) ($query['per_page'] ?? 20);
            $page = (int) ($query['page'] ?? 1);
            $all = array_values($this->items[$path]);

            return Http::response(['data' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil(count($all) / $perPage)),
                'data' => array_slice($all, ($page - 1) * $perPage, $perPage),
            ]]);
        }
    };

    Http::fake(fn (Request $request) => $spelt->handle($request));

    return $spelt;
}

beforeEach(function () {
    // Alvo fictício: o .env de DEV pode apontar para um Spelt real, e nada aqui pode sair para a rede.
    Http::preventStrayRequests();
    config([
        'services.spelt.url' => 'https://spelt.test',
        'services.spelt.api_key' => 'splt_test_catalogo',
        'spelt-catalog.category.app_url' => 'https://app.meuproduto.test',
    ]);
});

it('sem PRODUCT_PLATFORM_URL avisa que o card fica sem link de acesso', function () {
    $spelt = catalogSpelt();
    config(['spelt-catalog.category.app_url' => null]);

    $this->artisan('spelt:catalog:sync')
        ->expectsOutputToContain('categoria sem app_url')
        ->assertSuccessful();

    expect($spelt->bySlug('plan-category', 'meu-produto'))->not->toHaveKey('app_url');
});

it('cria o catálogo inteiro do zero', function () {
    $spelt = catalogSpelt();

    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    expect($spelt->items['plan-feature'])->toHaveCount(1)
        ->and($spelt->items['plan'])->toHaveCount(2)
        ->and($spelt->bySlug('plan-category', 'meu-produto'))->not->toBeNull()
        ->and($spelt->bySlug('plan-category', 'meu-produto')['app_url'])->toBe('https://app.meuproduto.test')
        ->and($spelt->bySlug('credit-type', 'credit'))->not->toBeNull();

    $pro = $spelt->bySlug('plan', 'pro');
    expect($pro['pricing']['monthly'])->toMatchArray(['price' => 297.0, 'popular' => true])
        ->and($pro['pricing'])->not->toHaveKey('annual')
        ->and($pro['trial_days'])->toBe(7)
        ->and($pro['settings'])->toBe(['allow_customer_upgrade' => true, 'allow_customer_downgrade' => true])
        ->and($pro['plan_category_id'])->toBe($spelt->bySlug('plan-category', 'meu-produto')['id'])
        ->and($spelt->link('pro', 'plan-feature-user')['custom_value'])->toBe('10')
        ->and($spelt->grants[$pro['id']][$spelt->bySlug('credit-type', 'credit')['id']])
        ->toMatchArray(['quantity' => 500, 'expiry_days' => 0, 'trial_mode' => 'fixed', 'trial_value' => 20]);
});

it('plano gratuito: validade e configuração próprias por cima das globais, e só mensal mesmo com desconto anual', function () {
    $spelt = catalogSpelt();
    config([
        'spelt-catalog.annual_discount' => 16.66667,
        'spelt-catalog.credit_expiry_days' => 90,
        'spelt-catalog.plans.free' => [
            'name' => 'Grátis',
            'price' => 0.00,
            'credits' => 10,
            'credit_expiry_days' => 30,
            'settings' => ['max_purchases_per_customer' => 1],
            'features' => ['plan-feature-user' => 1],
        ],
    ]);

    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    $creditType = $spelt->bySlug('credit-type', 'credit')['id'];
    $free = $spelt->bySlug('plan', 'free');
    $pro = $spelt->bySlug('plan', 'pro');

    expect((float) $free['pricing']['monthly']['price'])->toBe(0.0)
        ->and($free['pricing'])->not->toHaveKey('annual')
        ->and($free['settings'])->toBe(['allow_customer_upgrade' => true, 'allow_customer_downgrade' => true, 'max_purchases_per_customer' => 1])
        ->and($spelt->grants[$free['id']][$creditType])->toMatchArray(['quantity' => 10, 'expiry_days' => 30])
        ->and($pro['pricing'])->toHaveKey('annual')
        ->and($spelt->grants[$pro['id']][$creditType])->toMatchArray(['quantity' => 500, 'expiry_days' => 90]);
});

it('segunda execução não escreve nada', function () {
    $spelt = catalogSpelt();
    $this->artisan('spelt:catalog:sync')->assertSuccessful();
    $spelt->writes = [];

    $this->artisan('spelt:catalog:sync')
        ->expectsOutputToContain('Catálogo em dia')
        ->assertSuccessful();

    expect($spelt->writes)->toBe([]);
});

it('dry-run não grava nada', function () {
    $spelt = catalogSpelt();

    $this->artisan('spelt:catalog:sync --dry-run')
        ->expectsOutputToContain('[DRY-RUN]')
        ->assertSuccessful();

    expect($spelt->writes)->toBe([]);
});

it('valor editado na tela é mantido, a não ser com --sync-values', function () {
    $spelt = catalogSpelt();
    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    $starter = $spelt->bySlug('plan', 'starter');
    $creditType = $spelt->bySlug('credit-type', 'credit')['id'];
    $spelt->links[$starter['id']][$spelt->bySlug('plan-feature', 'plan-feature-user')['id']]['custom_value'] = '9';
    $spelt->items['plan'][$starter['id']]['pricing']['monthly']['price'] = 147;
    $spelt->items['plan'][$starter['id']]['name'] = 'Starter Plus';
    $spelt->grants[$starter['id']][$creditType]['quantity'] = 250;
    $spelt->writes = [];

    $this->artisan('spelt:catalog:sync')
        ->expectsOutputToContain('divergência (mantida)')
        ->assertSuccessful();

    expect($spelt->writes)->toBe([])
        ->and($spelt->link('starter', 'plan-feature-user')['custom_value'])->toBe('9')
        ->and($spelt->bySlug('plan', 'starter')['pricing']['monthly']['price'])->toBe(147)
        ->and($spelt->bySlug('plan', 'starter')['name'])->toBe('Starter Plus')
        ->and($spelt->grants[$starter['id']][$creditType]['quantity'])->toBe(250);

    $this->artisan('spelt:catalog:sync --sync-values')->assertSuccessful();

    expect($spelt->link('starter', 'plan-feature-user')['custom_value'])->toBe('2')
        ->and((float) $spelt->bySlug('plan', 'starter')['pricing']['monthly']['price'])->toBe(97.0)
        ->and($spelt->bySlug('plan', 'starter')['name'])->toBe('Starter')
        ->and($spelt->grants[$starter['id']][$creditType]['quantity'])->toBe(100);
});

it('alinhar não apaga o que só a tela configura', function () {
    $spelt = catalogSpelt();
    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    $pro = $spelt->bySlug('plan', 'pro');
    $creditType = $spelt->bySlug('credit-type', 'credit')['id'];
    $spelt->items['plan'][$pro['id']]['settings'] = ['max_purchases_per_customer' => 1];
    $spelt->grants[$pro['id']][$creditType]['expiry_days'] = 60;
    $spelt->grants[$pro['id']][$creditType]['quantity'] = 400;

    $this->artisan('spelt:catalog:sync --sync-values')->assertSuccessful();

    expect($spelt->bySlug('plan', 'pro')['settings'])->toBe([
        'max_purchases_per_customer' => 1,
        'allow_customer_upgrade' => true,
        'allow_customer_downgrade' => true,
    ])->and($spelt->grants[$pro['id']][$creditType])->toMatchArray(['quantity' => 500, 'expiry_days' => 60]);
});

it('validade da franquia diferente da tabela só é alinhada com --sync-values', function () {
    $spelt = catalogSpelt();
    config(['spelt-catalog.credit_expiry_days' => 90]);
    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    $pro = $spelt->bySlug('plan', 'pro')['id'];
    $creditType = $spelt->bySlug('credit-type', 'credit')['id'];
    $spelt->grants[$pro][$creditType]['expiry_days'] = 0;
    $spelt->writes = [];

    $this->artisan('spelt:catalog:sync')
        ->expectsOutputToContain('validade sem expiração')
        ->assertSuccessful();

    expect($spelt->writes)->toBe([]);

    $this->artisan('spelt:catalog:sync --sync-values')->assertSuccessful();

    expect($spelt->grants[$pro][$creditType])->toMatchArray(['quantity' => 500, 'expiry_days' => 90, 'trial_mode' => 'fixed', 'trial_value' => 20]);
});

it('com mais de 20 itens, acha o slug fora da primeira página e não duplica', function () {
    $spelt = catalogSpelt();
    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    // 120 itens de outros produtos do mesmo Seller em cada recurso, À FRENTE dos da tabela na listagem.
    foreach (['plan-category', 'credit-type', 'plan-feature', 'plan'] as $resource) {
        $existing = $spelt->items[$resource];
        $spelt->items[$resource] = [];
        foreach (range(1, 120) as $i) {
            $spelt->seed($resource, ['slug' => "outro-produto-{$i}", 'name' => "Outro {$i}", 'plan_category_id' => null]);
        }
        $spelt->items[$resource] += $existing;
    }
    $spelt->writes = [];

    $this->artisan('spelt:catalog:sync')->assertSuccessful();
    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    expect($spelt->writes)->toBe([])
        ->and($spelt->items['plan-category'])->toHaveCount(121)
        ->and($spelt->items['credit-type'])->toHaveCount(121)
        ->and($spelt->items['plan-feature'])->toHaveCount(121)
        ->and($spelt->items['plan'])->toHaveCount(122);
});

it('arquiva o legado e não toca plano fora da tabela', function () {
    $spelt = catalogSpelt();
    $legacy = $spelt->seed('plan', ['slug' => 'basico', 'name' => 'Básico', 'plan_category_id' => null]);
    $other = $spelt->seed('plan', ['slug' => 'outro-produto', 'name' => 'Outro', 'plan_category_id' => null]);
    $feature = $spelt->seed('plan-feature', ['slug' => 'plan-feature-seat', 'name' => 'Assentos']);
    config(['spelt-catalog.legacy' => ['plans' => ['basico'], 'features' => ['plan-feature-seat']]]);

    $this->artisan('spelt:catalog:sync')->assertSuccessful();

    expect($spelt->items['plan'][$legacy['id']]['status'])->toBe('archived')
        ->and($spelt->items['plan-feature'][$feature['id']]['status'])->toBe('archived')
        ->and($spelt->items['plan'][$other['id']])->toBe($other);
});

it('em produção pede confirmação, e --force pula', function () {
    $spelt = catalogSpelt();
    $this->app['env'] = 'production';

    $this->artisan('spelt:catalog:sync')
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertFailed();

    expect($spelt->writes)->toBe([]);

    $this->artisan('spelt:catalog:sync --force')->assertSuccessful();

    expect($spelt->items['plan'])->toHaveCount(2);
});

it('falha do Spelt aborta sem dizer que o catálogo está em dia', function () {
    Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    $this->artisan('spelt:catalog:sync --dry-run')
        ->expectsOutputToContain('Falha ao listar plan-category')
        ->doesntExpectOutputToContain('Catálogo em dia')
        ->assertFailed();
});

it('recusa tabela incompleta sem chamar o Spelt', function () {
    catalogSpelt();
    config(['spelt-catalog.plans.pro.features' => []]);

    $this->artisan('spelt:catalog:sync')
        ->expectsOutputToContain('Plano pro sem valor para')
        ->assertFailed();

    Http::assertNothingSent();
});
