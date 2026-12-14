<?php

use App\Enums\Status\Billing\CreditRefundOutcome;
use App\Models\Billing\CreditRefund;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use App\Services\Billing\CreditRefundService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Devolução de crédito ao cliente (CreditRefundService, 2026-12-14; veio da Fábrica de Lead). O kit traz a política
 * vazia; os testes declaram um motivo próprio no config.
 */

/** Spelt falso: o tipo de crédito do catálogo e as concessões recebidas, com a chave de idempotência de cada uma. */
class FakeSpeltRefunds
{
    /** @var list<array{body: array, key: string|null}> */
    public array $grants = [];

    /** Respostas forçadas para as próximas concessões (ex.: [503] = a primeira falha). */
    public array $grantStatuses = [];

    public int $creditTypeCalls = 0;

    public function handle(Request $request)
    {
        if (str_contains($request->url(), '/credit-type')) {
            $this->creditTypeCalls++;

            return Http::response(['data' => ['data' => [
                ['id' => '01CREDITTYPE00000000000000', 'slug' => config('spelt-catalog.credit_type.slug')],
            ], 'last_page' => 1]]);
        }

        if (str_ends_with($request->url(), '/credit/grant')) {
            $status = array_shift($this->grantStatuses) ?? 201;

            if ($status >= 400) {
                return Http::response(['message' => 'fora'], $status);
            }

            $this->grants[] = ['body' => $request->data(), 'key' => $request->header('Idempotency-Key')[0] ?? null];

            return Http::response(['data' => ['object' => 'credit', 'id' => count($this->grants)]], 201);
        }

        return Http::response(['data' => []]);
    }
}

function refundSpelt(): FakeSpeltRefunds
{
    $spelt = new FakeSpeltRefunds;
    Http::fake(fn (Request $request) => $spelt->handle($request));

    return $spelt;
}

/** Conta no plano `$plan` (Pro: franquia de 500), renovando em 20 dias. */
function refundAccount(string $plan = 'pro', ?Carbon $periodEnd = null): Account
{
    $account = Account::factory()->create(['spelt_tenant_id' => (string) Str::ulid()]);
    Subscription::create([
        'account_id' => $account->id, 'status' => 'active', 'has_access' => true,
        'plan_slug' => $plan, 'current_period_end' => $periodEnd ?? now()->addDays(20),
    ]);

    return $account;
}

beforeEach(fn () => config(['credits.refunds' => ['service_failure' => ['cap_percent' => 2]]]));

it('a política vazia do kit não devolve nada nem promete na tela', function () {
    $spelt = refundSpelt();
    config(['credits.refunds' => []]);
    $account = refundAccount();
    $refunds = app(CreditRefundService::class);

    expect($refunds->request($account, 'service_failure', 'job:1'))->toBe(CreditRefundOutcome::NOT_ALLOWED)
        ->and($refunds->allowance($account, 'service_failure'))->toMatchArray(['enabled' => false, 'cap' => 0])
        ->and($refunds->allowances($account))->toBe([])
        ->and(CreditRefund::count())->toBe(0)
        ->and($spelt->grants)->toBeEmpty();
});

it('motivo fora da política não devolve', function () {
    $spelt = refundSpelt();
    $account = refundAccount();

    expect(app(CreditRefundService::class)->request($account, 'goodwill', 'goodwill:1'))->toBe(CreditRefundOutcome::NOT_ALLOWED)
        ->and($spelt->grants)->toBeEmpty();
});

it('dentro do teto, um pedido vira uma concessão no Spelt, com a validade e a chave da referência', function () {
    $spelt = refundSpelt();
    config(['spelt-catalog.plans.pro.credit_expiry_days' => 45]);
    $account = refundAccount();
    $refunds = app(CreditRefundService::class);

    expect($refunds->request($account, 'service_failure', 'job:1', 3, meta: ['job' => 1]))->toBe(CreditRefundOutcome::REQUESTED)
        // Pro: 2% de 500 = 10.
        ->and($refunds->allowance($account, 'service_failure'))->toMatchArray(['enabled' => true, 'cap' => 10, 'used' => 3, 'remaining' => 7])
        ->and($refunds->allowances($account))->toHaveKey('service_failure');

    expect($spelt->grants)->toHaveCount(1)
        ->and($spelt->grants[0]['body'])->toMatchArray([
            'customer_id' => $account->spelt_tenant_id,
            'credit_type_id' => '01CREDITTYPE00000000000000',
            'quantity' => 3,
            'expiry_days' => 45,
            'metadata' => ['reason' => 'service_failure', 'reference' => 'job:1'],
        ])
        ->and($spelt->grants[0]['key'])->toBe('credit-refund:job:1');

    $refund = CreditRefund::sole();
    expect($refund->refunded_at)->not->toBeNull()
        ->and($refund->spelt_credit_id)->toBe('1')
        ->and($refund->state())->toBe('refunded');
});

it('a referência repetida, o job e o flush juntos não concedem de novo', function () {
    $spelt = refundSpelt();
    $account = refundAccount();
    $refunds = app(CreditRefundService::class);

    $refunds->request($account, 'service_failure', 'job:1');

    expect($refunds->request($account, 'service_failure', 'job:1'))->toBe(CreditRefundOutcome::ALREADY);

    // O job já confirmou: reenviar e passar o flush não vão ao Spelt.
    expect($refunds->send(CreditRefund::sole()))->toBeTrue();
    $this->travel(10)->minutes();
    $this->artisan('spelt:credit:flush')->assertSuccessful();

    expect($spelt->grants)->toHaveCount(1)
        ->and($spelt->creditTypeCalls)->toBe(1)
        ->and(CreditRefund::sole()->attempts)->toBe(1);
});

it('no teto, cap_reached e nada vai ao Spelt', function () {
    $spelt = refundSpelt();
    $account = refundAccount();
    $refunds = app(CreditRefundService::class);

    expect($refunds->request($account, 'service_failure', 'job:1', 8))->toBe(CreditRefundOutcome::REQUESTED)
        ->and($refunds->request($account, 'service_failure', 'job:2', 3))->toBe(CreditRefundOutcome::CAP_REACHED)
        ->and($refunds->request($account, 'service_failure', 'job:3', 2))->toBe(CreditRefundOutcome::REQUESTED)
        ->and($refunds->request($account, 'service_failure', 'job:4'))->toBe(CreditRefundOutcome::CAP_REACHED)
        ->and($refunds->allowance($account, 'service_failure'))->toMatchArray(['used' => 10, 'remaining' => 0]);

    expect($spelt->grants)->toHaveCount(2)
        ->and(CreditRefund::count())->toBe(2);
});

it('o teto do anual conta por mês da franquia e volta no mês seguinte', function () {
    refundSpelt();
    // Renovação daqui a 11 meses e 10 dias: o mês corrente da franquia termina em 10 dias.
    $renewal = now()->addMonthsNoOverflow(11)->addDays(10);
    $account = refundAccount('pro', $renewal);
    $refunds = app(CreditRefundService::class);

    [$start, $end] = $refunds->cycle($account);

    expect($end->toDateString())->toBe($renewal->copy()->subMonthsNoOverflow(11)->toDateString())
        ->and($start->toDateString())->toBe($end->copy()->subMonthNoOverflow()->toDateString())
        ->and(now()->between($start, $end))->toBeTrue();

    expect($refunds->request($account, 'service_failure', 'job:1', 10))->toBe(CreditRefundOutcome::REQUESTED)
        ->and($refunds->request($account, 'service_failure', 'job:2'))->toBe(CreditRefundOutcome::CAP_REACHED);

    $this->travel(11)->days();

    expect($refunds->request($account->fresh(), 'service_failure', 'job:2'))->toBe(CreditRefundOutcome::REQUESTED);
});

it('o mês da franquia conta da renovação, sem escorregar do dia 31', function () {
    $this->travelTo(Carbon::parse('2026-12-14 12:00:00'));
    $account = refundAccount('pro', Carbon::parse('2027-10-31 03:00:00'));

    [$start, $end] = app(CreditRefundService::class)->cycle($account);

    // Mês a mês a partir de 31/10 seria 30/11 → 30/12; da renovação, 31/12.
    expect($start->toDateTimeString())->toBe('2026-11-30 03:00:00')
        ->and($end->toDateTimeString())->toBe('2026-12-31 03:00:00');
});

it('com o Spelt fora, a devolução fica pendente e o flush a confirma depois, sem duplicar', function () {
    $spelt = refundSpelt();
    $spelt->grantStatuses = [503];
    $account = refundAccount();
    $refunds = app(CreditRefundService::class);

    expect($refunds->request($account, 'service_failure', 'job:1'))->toBe(CreditRefundOutcome::REQUESTED)
        ->and(CreditRefund::sole()->state())->toBe('pending');

    // O flush só pega o que o job já teve tempo de enviar.
    $this->artisan('spelt:credit:flush')->assertSuccessful();
    expect($spelt->grants)->toBeEmpty();

    $this->travel(6)->minutes();
    $this->artisan('spelt:credit:flush')->assertSuccessful();

    expect($spelt->grants)->toHaveCount(1)
        ->and($spelt->grants[0]['key'])->toBe('credit-refund:job:1')
        ->and(CreditRefund::sole()->refunded_at)->not->toBeNull()
        ->and(CreditRefund::sole()->attempts)->toBe(2);

    // Confirmado, não vai de novo.
    $this->travel(6)->minutes();
    $this->artisan('spelt:credit:flush')->assertSuccessful();
    expect($spelt->grants)->toHaveCount(1);
});

it('o flush falha e avisa enquanto o Spelt segue fora', function () {
    $spelt = refundSpelt();
    $spelt->grantStatuses = [503, 503, 503];
    $account = refundAccount();
    app(CreditRefundService::class)->request($account, 'service_failure', 'job:1');

    $this->travel(61)->minutes();

    $this->artisan('spelt:credit:flush')
        ->expectsOutputToContain('Falhas, que voltam no próximo ciclo: 1')
        ->expectsOutputToContain('1 devolução(ões) sem confirmação')
        ->assertFailed();

    expect(CreditRefund::sole()->refunded_at)->toBeNull();
});

it('sem validade em dias no catálogo, o lote usa a de credits.refund_expiry_days', function () {
    $spelt = refundSpelt();
    config([
        'spelt-catalog.credit_expiry_days' => 0, // 0 = nunca expira, que o credit/grant não aceita
        'credits.refund_expiry_days' => 60,
    ]);
    $refunds = app(CreditRefundService::class);

    $refunds->request(refundAccount(), 'service_failure', 'job:1');

    config(['spelt-catalog.credit_expiry_days' => 120]);
    $refunds->request(refundAccount(), 'service_failure', 'job:2');

    expect($spelt->grants[0]['body']['expiry_days'])->toBe(60)
        ->and($spelt->grants[1]['body']['expiry_days'])->toBe(120);
});

it('o teto segue a franquia do plano do catálogo, e plano sem franquia não devolve', function () {
    refundSpelt();
    $refunds = app(CreditRefundService::class);

    // Starter: 2% de 100 = 2.
    expect($refunds->cap(refundAccount('starter'), 'service_failure'))->toBe(2);

    $account = refundAccount('unknown');
    expect($refunds->cap($account, 'service_failure'))->toBe(0)
        ->and($refunds->request($account, 'service_failure', 'job:1'))->toBe(CreditRefundOutcome::CAP_REACHED);
});
