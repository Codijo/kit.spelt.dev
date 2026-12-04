<?php

use App\Models\Billing\CreditLedger;
use App\Models\Core\Account\Account;
use App\Services\Billing\CreditService;
use App\Services\Spelt\WebhookProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * O saldo é do Spelt; o produto consome no ledger e reporta (CreditUsageReporter).
 *
 * O Spelt falso guarda um lote só e o que foi consumido nele, para os testes verem o efeito
 * do consumo reportado no `quantity_remaining` que volta no vencimento.
 */
class FakeSpeltCredits
{
    public int $granted = 0;

    public int $used = 0;

    public bool $expired = false;

    /** @var list<array{quantity: int, reference: string}> */
    public array $consumes = [];

    public int $balanceCalls = 0;

    /** Respostas forçadas para o próximo consumo (ex.: [500] = a primeira chamada falha). */
    public array $consumeStatuses = [];

    public function remaining(): int
    {
        return $this->expired ? 0 : max(0, $this->granted - $this->used);
    }

    public function handle(Request $request)
    {
        if (str_ends_with($request->url(), '/balance')) {
            $this->balanceCalls++;
            $debt = max(0, $this->used - $this->granted);

            return Http::response(['data' => [
                'total_available' => $this->remaining(),
                'total_debt' => $debt,
                'net_available' => $this->remaining() - $debt,
                'batches' => [],
            ]]);
        }

        if (str_ends_with($request->url(), '/consume')) {
            $status = array_shift($this->consumeStatuses) ?? 200;

            if ($status !== 200) {
                return Http::response(['message' => 'erro'], $status);
            }

            // Replay por reference, como o Spelt: não debita de novo.
            if (! collect($this->consumes)->contains('reference', $request['reference'])) {
                $this->consumes[] = ['quantity' => $request['quantity'], 'reference' => $request['reference']];
                $this->used += $request['quantity'];
            }

            return Http::response(['data' => ['total_consumed' => $request['quantity']]]);
        }

        return Http::response(['data' => []]);
    }
}

function fakeSpelt(): FakeSpeltCredits
{
    $spelt = new FakeSpeltCredits;
    Http::fake(fn (Request $request) => $spelt->handle($request));

    return $spelt;
}

function speltAccount(): Account
{
    return Account::factory()->create(['spelt_tenant_id' => '01M1P7WFZGF0E570YSHYJ7376K']);
}

function consumeCredits(Account $account, int $count, string $prefix = 'generation'): void
{
    for ($i = 0; $i < $count; $i++) {
        app(CreditService::class)->consume($account, 1, "{$prefix}:{$i}");
    }
}

it('o saldo é o do Spelt menos o consumo que ainda não foi contado lá', function () {
    $spelt = fakeSpelt();
    $spelt->granted = 400;
    $account = speltAccount();

    consumeCredits($account, 3);

    expect($account->creditBalance())->toBe(397)
        ->and($account->creditBalance())->toBe(397)
        // A segunda leitura sai do cache.
        ->and($spelt->balanceCalls)->toBe(1);
});

it('sem resposta do Spelt o saldo cai no ledger local, e não pergunta de novo a cada leitura', function () {
    // 503 = Spelt fora; o mesmo vale para a conta do dev:token, que o Spelt não conhece (403).
    Http::fake(['*' => Http::response(['message' => 'fora'], 503)]);
    $account = speltAccount();
    app(CreditService::class)->grant($account, 50);
    consumeCredits($account, 5);

    expect($account->creditBalance())->toBe(45)
        ->and($account->creditBalance())->toBe(45);

    Http::assertSentCount(1);
});

it('o flush manda o consumo num envio só e tira as linhas da fila', function () {
    $spelt = fakeSpelt();
    $spelt->granted = 100;
    $account = speltAccount();
    consumeCredits($account, 3);

    $this->artisan('spelt:credit:flush')->assertSuccessful();

    expect($spelt->consumes)->toHaveCount(1)
        ->and($spelt->consumes[0]['quantity'])->toBe(3)
        ->and(app(CreditService::class)->pendingUsage($account))->toBe(0)
        // Depois do envio o Spelt já conta o consumo, e o pendente não desconta de novo.
        ->and($account->creditBalance())->toBe(97);

    $this->artisan('spelt:credit:flush')->assertSuccessful();

    expect($spelt->consumes)->toHaveCount(1);
});

it('o retry depois de falha reenvia o mesmo grupo com a mesma referência', function () {
    $spelt = fakeSpelt();
    $spelt->granted = 100;
    $spelt->consumeStatuses = [500];
    $account = speltAccount();
    consumeCredits($account, 2);

    $this->artisan('spelt:credit:flush')->assertFailed();

    $reference = CreditLedger::where('account_id', $account->id)->value('spelt_report_reference');

    expect($spelt->consumes)->toBeEmpty()
        ->and($reference)->not->toBeNull()
        // O que falhou ainda é crédito gasto: continua descontando.
        ->and($account->creditBalance())->toBe(98);

    // Consumo novo depois da falha vai num grupo próprio, sem mudar o que vai no retry.
    consumeCredits($account, 1, 'late');

    $this->artisan('spelt:credit:flush')->assertSuccessful();

    expect($spelt->consumes)->toHaveCount(2)
        ->and($spelt->consumes[0])->toBe(['quantity' => 2, 'reference' => $reference])
        ->and($spelt->consumes[1]['quantity'])->toBe(1)
        ->and($spelt->consumes[1]['reference'])->not->toBe($reference);
});

it('500 concedidos, 300 consumidos e o lote vence: o saldo fica em zero, não em −300', function () {
    $spelt = fakeSpelt();
    $account = speltAccount();
    $webhooks = app(WebhookProcessor::class);

    $spelt->granted = 500;
    $webhooks->handle('seller.credit.granted', ['id' => 'cred_1', 'customer_id' => $account->spelt_tenant_id, 'quantity_granted' => 500]);

    consumeCredits($account, 300);
    $this->artisan('spelt:credit:flush')->assertSuccessful();

    // O Spelt vence o lote com o que sobrou dele, já descontado o consumo reportado.
    $remaining = $spelt->remaining();
    $spelt->expired = true;
    $webhooks->handle('seller.credit.expired', ['id' => 'cred_1', 'customer_id' => $account->spelt_tenant_id, 'quantity_remaining' => $remaining]);

    expect($remaining)->toBe(200)
        ->and(app(CreditService::class)->ledgerBalance($account))->toBe(0)
        ->and($account->creditBalance())->toBe(0);

    // Retry do webhook não vence duas vezes.
    $webhooks->handle('seller.credit.expired', ['id' => 'cred_1', 'customer_id' => $account->spelt_tenant_id, 'quantity_remaining' => $remaining]);

    expect(app(CreditService::class)->ledgerBalance($account))->toBe(0);
});

it('a concessão apaga o saldo em cache', function () {
    $spelt = fakeSpelt();
    $account = speltAccount();

    expect($account->creditBalance())->toBe(0);

    $spelt->granted = 100;
    app(WebhookProcessor::class)->handle('seller.credit.granted', ['id' => 'cred_2', 'customer_id' => $account->spelt_tenant_id, 'quantity_granted' => 100]);

    expect($account->creditBalance())->toBe(100);
});

it('o dry-run não envia e aponta consumo mais antigo que um vencimento', function () {
    $spelt = fakeSpelt();
    $account = speltAccount();
    consumeCredits($account, 2);

    $this->travel(1)->minutes();
    app(CreditService::class)->expire($account, 10, 'cred_old');

    $this->artisan('spelt:credit:flush --dry-run')
        ->expectsOutputToContain('debitar o cliente duas vezes')
        ->assertSuccessful();

    expect($spelt->consumes)->toBeEmpty()
        ->and(CreditLedger::whereNotNull('spelt_report_reference')->count())->toBe(0);
});

it('o reconcile avisa quando o ledger local não fecha com o Spelt', function () {
    $spelt = fakeSpelt();
    $spelt->granted = 80;
    $account = speltAccount();
    // O ledger acha que tem 100: um vencimento ou uma revogação não chegou aqui.
    app(CreditService::class)->grant($account, 100);
    consumeCredits($account, 5);

    $this->artisan("spelt:reconcile --account={$account->id}")
        ->expectsOutputToContain('ledger local difere do Spelt em 20 crédito(s)')
        ->assertSuccessful();
});

it('Spelt sem resposta no reconcile é erro, e a conta fica como está: não perde o acesso', function () {
    $account = speltAccount();
    \App\Models\Billing\Subscription::updateOrCreate(['account_id' => $account->id], ['status' => \App\Enums\Status\Billing\SubscriptionStatus::ACTIVE, 'has_access' => true]);
    Http::fake(['*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    $this->artisan("spelt:reconcile --account={$account->id}")
        ->expectsOutputToContain('sem resposta do Spelt (HTTP 401); nada foi alterado')
        ->expectsOutputToContain('Reconciliadas: 0. Erros: 1.')
        ->assertFailed();

    expect($account->subscription->fresh()->has_access)->toBeTrue();
});

it('lista vazia do Spelt, com resposta, continua travando o acesso', function () {
    $account = speltAccount();
    \App\Models\Billing\Subscription::updateOrCreate(['account_id' => $account->id], ['status' => \App\Enums\Status\Billing\SubscriptionStatus::ACTIVE, 'has_access' => true]);
    Http::fake(['*' => Http::response(['data' => []])]);

    $this->artisan("spelt:reconcile --account={$account->id}")->assertSuccessful();

    expect($account->subscription->fresh()->has_access)->toBeFalse();
});

// ── Quem decide se a conta pode consumir é o Spelt (`can_consume`) ─────────

it('pós-pago com saldo negativo segue podendo consumir: vale o can_consume do Spelt', function () {
    Http::fake(['*/balance' => Http::response(['data' => [
        'net_available' => -120, 'total_available' => 0, 'total_debt' => 120, 'can_consume' => true,
        'overage' => ['unit_price' => 0.05, 'block_size' => 1], 'credit_limit' => null,
    ]])]);
    $account = speltAccount();

    expect(app(CreditService::class)->canConsume($account))->toBeTrue()
        ->and($account->creditBalance())->toBe(-120);
});

it('o Spelt recusa o consumo mesmo com saldo positivo quando diz can_consume false', function () {
    Http::fake(['*/balance' => Http::response(['data' => ['net_available' => 10, 'can_consume' => false]])]);

    expect(app(CreditService::class)->canConsume(speltAccount()))->toBeFalse();
});

it('sem o campo, ou com valor que não é booleano, vale a régua de quem não tem excedente', function (mixed $canConsume, int $net, bool $expected) {
    $data = ['net_available' => $net] + ($canConsume === 'ausente' ? [] : ['can_consume' => $canConsume]);
    Http::fake(['*/balance' => Http::response(['data' => $data])]);

    expect(app(CreditService::class)->canConsume(speltAccount()))->toBe($expected);
})->with([
    'ausente, com saldo' => ['ausente', 5, true],
    'ausente, no zero' => ['ausente', 0, true],
    'ausente, negativo' => ['ausente', -1, false],
    'null, com saldo' => [null, 5, true],
    'texto "false", com saldo' => ['false', 5, true],
]);

it('sem resposta do Spelt, o can_consume cai no ledger local e não bloqueia quem tem saldo', function () {
    Http::fake(['*' => Http::response(['message' => 'fora'], 503)]);
    $account = speltAccount();
    app(CreditService::class)->grant($account, 10);

    expect(app(CreditService::class)->canConsume($account))->toBeTrue();
});

it('pré-pago: quem já gastou o saldo no intervalo do envio não consome mais, mesmo com o Spelt dizendo que pode', function () {
    Http::fake(['*/balance' => Http::response(['data' => ['net_available' => 5, 'can_consume' => true, 'overage' => null]])]);
    $account = speltAccount();
    consumeCredits($account, 8);

    expect(app(CreditService::class)->canConsume($account))->toBeFalse();
});

it('pós-pago: o consumo pendente além do lote não trava, vai para a fatura', function () {
    Http::fake(['*/balance' => Http::response(['data' => [
        'net_available' => 5, 'can_consume' => true, 'overage' => ['unit_price' => 0.05, 'block_size' => 1], 'credit_limit' => 1000,
    ]])]);
    $account = speltAccount();
    consumeCredits($account, 8);

    expect(app(CreditService::class)->canConsume($account))->toBeTrue();
});

// ── O reconcile lê só os lotes do customer ──────────────────────────────

it('a leitura dos lotes vai ao Spelt com o filtro do customer, do status e da página', function () {
    // Regressão de 2026-12-04: o `get()` mandava uma query vazia, e o cliente HTTP trocava por ela a
    // query string escrita no caminho. O reconcile lia `/credit` sem `customer_id`.
    Http::fake(['*' => Http::response(['data' => []])]);

    app(\App\Services\Spelt\SpeltClient::class)->getCustomerCredits('01M1P7WFZGF0E570YSHYJ7376K');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/credit?')
        && $request['customer_id'] === '01M1P7WFZGF0E570YSHYJ7376K'
        && $request['status'] === 'active'
        && (int) $request['per_page'] === 100);
});
