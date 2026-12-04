<?php

use App\Enums\Status\Spelt\ProductNotificationStatus;
use App\Enums\Type\Spelt\ProductNotificationEvent;
use App\Jobs\Spelt\ProductNotificationJob;
use App\Models\Core\Account\Account;
use App\Models\Spelt\ProductNotification;
use App\Services\Core\Account\AccountPurgeService;
use App\Services\Spelt\ProductNotifier;
use App\Services\Spelt\SpeltClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Notificações do produto pelo Spelt — o disparo e quando repetir
|--------------------------------------------------------------------------
|
| A `Idempotency-Key` do Spelt não expira: a mesma chave devolve o mesmo disparo
| para sempre. Ela identifica o FATO, e a nova tentativa só é segura com ela. Por
| isso os casos olham o que foi ENVIADO: `Http::fake()` responde a qualquer coisa.
|
| Contrato: docs/technical/spelt-product-notifications.md.
|
*/

const NOTIFICATION_URL = 'https://api.spelt.test/api/seller/external/v1/notification';
const NOTIFICATION_TENANT = '01TENANT00000000000000000A';
const NOTIFICATION_KEY = 'usage.limit_reached:01TENANT00000000000000000A:contacts:2026-12';

beforeEach(function () {
    config([
        'services.spelt.url' => 'https://api.spelt.test',
        'services.spelt.api_key' => 'splt_test_suite',
        'services.spelt.notifications.enabled' => true,
    ]);
});

/** O corpo do disparo, como o Spelt devolve em `201`, `200` e `GET`. */
function sentNotification(array $channels = [['channel' => 'email', 'status' => 'queued', 'reason' => null]]): array
{
    return ['data' => [
        'object' => 'notification',
        'id' => '01KBW3J8Y5N6M2Q4R7T9V1X3ZA',
        'event' => 'usage.limit_reached',
        'customer_id' => NOTIFICATION_TENANT,
        'channels' => array_map(fn (array $channel) => $channel + ['deliveries' => []], $channels),
    ]];
}

function notifiedAccount(): Account
{
    return Account::factory()->create(['spelt_tenant_id' => NOTIFICATION_TENANT]);
}

/** Um fato já gravado, pronto para o job. */
function pendingNotification(array $attributes = []): ProductNotification
{
    return ProductNotification::create($attributes + [
        'account_id' => $attributes['account_id'] ?? notifiedAccount()->id,
        'spelt_tenant_id' => NOTIFICATION_TENANT,
        'event' => ProductNotificationEvent::USAGE_LIMIT_REACHED->value,
        'idempotency_key' => NOTIFICATION_KEY,
        'data' => ['feature' => 'Contatos', 'limit' => '1.000'],
        'status' => ProductNotificationStatus::PENDING,
        'attempts' => 0,
    ]);
}

/** Roda o job como a fila rodaria a tentativa `$attempt`. */
function runNotificationJob(ProductNotification $notification, int $attempt = 1): ProductNotificationJob
{
    $job = (new ProductNotificationJob($notification->id))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;

    $job->handle(app(ProductNotifier::class));

    return $job;
}

// ── SpeltClient::sendNotification() ──────────────────────────────────────────

it('manda a chave do fato no Idempotency-Key', function () {
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification(), 201)]);

    $sent = app(SpeltClient::class)->sendNotification(
        'usage.limit_reached',
        NOTIFICATION_TENANT,
        ['feature' => 'Contatos', 'limit' => '1.000'],
        NOTIFICATION_KEY,
    );

    expect($sent['id'])->toBe('01KBW3J8Y5N6M2Q4R7T9V1X3ZA');

    Http::assertSent(function (Request $request) {
        expect($request->method())->toBe('POST')
            ->and($request->url())->toBe(NOTIFICATION_URL)
            // Um valor só: dois headers fariam o Spelt ler um deles, e não há garantia de qual.
            ->and($request->header('Idempotency-Key'))->toBe([NOTIFICATION_KEY])
            // `channels` nulo não vai: sem ele, o Spelt usa os canais ativos na notificação.
            ->and($request->data())->toBe([
                'event' => 'usage.limit_reached',
                'customer_id' => NOTIFICATION_TENANT,
                'data' => ['feature' => 'Contatos', 'limit' => '1.000'],
            ]);

        return true;
    });
});

it('a recusa devolve null, e o lastError traz o code do corpo e o Retry-After', function (int $status, array $body, array $headers, ?string $code, ?int $retryAfter) {
    Http::fake([NOTIFICATION_URL => Http::response($body, $status, $headers)]);
    $client = app(SpeltClient::class);

    expect($client->sendNotification('usage.limit_reached', NOTIFICATION_TENANT, [], 'chave-do-fato'))->toBeNull()
        ->and($client->lastError()['status'])->toBe($status)
        ->and($client->lastError()['code'])->toBe($code)
        ->and($client->lastError()['retry_after'])->toBe($retryAfter);

    // O cliente HTTP não repete por dentro: uma chamada, uma requisição.
    Http::assertSentCount(1);
})->with([
    'aviso desligado' => [400, ['message' => 'Notificação inativa.', 'code' => 'notification_inactive'], [], 'notification_inactive', null],
    'cliente de outra conta' => [404, ['message' => 'Cliente não encontrado.', 'code' => 'customer_not_found'], [], 'customer_not_found', null],
    'limite por minuto' => [429, ['message' => 'Muitas requisições.'], ['Retry-After' => '42'], null, 42],
    'Spelt fora do ar' => [503, ['message' => 'Indisponível.'], [], null, null],
]);

it('2xx sem o disparo no corpo é erro de protocolo', function () {
    Http::fake([NOTIFICATION_URL => Http::response('<html>borda</html>', 200)]);
    $client = app(SpeltClient::class);

    expect($client->sendNotification('usage.limit_reached', NOTIFICATION_TENANT, [], 'chave-do-fato'))->toBeNull()
        ->and($client->lastError()['code'])->toBe(SpeltClient::INVALID_RESPONSE);
});

// ── ProductNotifier::notify() ────────────────────────────────────────────────

it('a chave do fato sai do evento, do tenant e do que identifica o fato', function () {
    $account = notifiedAccount();

    expect(ProductNotifier::keyFor(ProductNotificationEvent::USAGE_LIMIT_REACHED, $account, 'contacts', '2026-12'))
        ->toBe(NOTIFICATION_KEY);
});

it('grava o fato uma vez e enfileira uma vez, mesmo detectado de novo', function () {
    Queue::fake();
    $account = notifiedAccount();
    $notifier = app(ProductNotifier::class);

    $first = $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, NOTIFICATION_KEY, ['limit' => '1.000'], ['current' => 1000]);
    $second = $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, NOTIFICATION_KEY, ['limit' => '1.000'], ['current' => 1000]);

    expect($second->id)->toBe($first->id)
        ->and(ProductNotification::count())->toBe(1)
        ->and($first->fresh()->account_id)->toBe($account->id)
        ->and($first->fresh()->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($first->fresh()->context)->toBe(['current' => 1000]);

    Queue::assertPushed(ProductNotificationJob::class, 1);
    Queue::assertPushed(ProductNotificationJob::class, fn (ProductNotificationJob $job) => $job->notificationId === $first->id);
});

it('o mesmo fato notificado duas vezes gera um envio só ao Spelt', function () {
    // Fila em modo sync (TestCase): o job roda dentro do notify().
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification(), 201)]);
    $account = notifiedAccount();
    $notifier = app(ProductNotifier::class);

    $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, NOTIFICATION_KEY, ['limit' => '1.000']);
    $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, NOTIFICATION_KEY, ['limit' => '1.000']);

    Http::assertSentCount(1);
    expect(ProductNotification::sole()->status)->toBe(ProductNotificationStatus::ACCEPTED);
});

it('qualquer falha ao gravar fica no log e não estoura em quem detectou', function () {
    Queue::fake();
    Log::spy();
    $account = notifiedAccount();

    // Chave acima do contrato do Spelt (255): a mesma saída de um banco fora do ar.
    $result = app(ProductNotifier::class)->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, str_repeat('k', 256));

    expect($result)->toBeNull()
        ->and(ProductNotification::count())->toBe(0);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => str_contains($message, 'Falha ao gravar')
        && str_contains($context['error'], '255'));
});

it('linha pendente que perdeu o job é reenfileirada na detecção seguinte, e só ela', function () {
    // O `dispatch` pode falhar depois do INSERT (Redis fora), e sem isso a linha ficaria
    // `pending` para sempre: a detecção seguinte cai na linha existente.
    Queue::fake();
    $account = notifiedAccount();
    $orphan = pendingNotification(['account_id' => $account->id, 'idempotency_key' => 'fato-orfao']);
    $orphan->forceFill(['updated_at' => now()->subMinutes(ProductNotifier::ORPHAN_AFTER_MINUTES + 1)])->saveQuietly();
    pendingNotification(['account_id' => $account->id, 'idempotency_key' => 'fato-recente']);
    $notifier = app(ProductNotifier::class);

    $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, 'fato-orfao');
    $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, 'fato-orfao');
    $notifier->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, 'fato-recente');

    Queue::assertPushed(ProductNotificationJob::class, 1);
    Queue::assertPushed(ProductNotificationJob::class, fn (ProductNotificationJob $job) => $job->notificationId === $orphan->id);
});

it('conta sem vínculo com o Spelt não grava fato', function () {
    Queue::fake();
    $account = new Account(['name' => 'Sem vínculo']);

    expect(app(ProductNotifier::class)->notify($account, ProductNotificationEvent::USAGE_LIMIT_REACHED, 'chave-do-fato'))->toBeNull()
        ->and(ProductNotification::count())->toBe(0);
    Queue::assertNothingPushed();
});

// ── ProductNotificationJob: o disparo e a regra de repetição ────────────────

it('201 grava o id do disparo e os canais, e termina', function () {
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification([
        ['channel' => 'email', 'status' => 'queued', 'reason' => null],
        ['channel' => 'in_app', 'status' => 'skipped', 'reason' => 'no_users'],
    ]), 201)]);
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    $fresh = $notification->fresh();
    expect($fresh->status)->toBe(ProductNotificationStatus::ACCEPTED)
        ->and($fresh->spelt_notification_id)->toBe('01KBW3J8Y5N6M2Q4R7T9V1X3ZA')
        ->and($fresh->sent_at)->not->toBeNull()
        ->and($fresh->attempts)->toBe(1)
        // Canal pulado não é erro: o `201` vem do mesmo jeito, e não se repete.
        ->and($fresh->channels)->toBe([
            ['channel' => 'email', 'status' => 'queued', 'reason' => null],
            ['channel' => 'in_app', 'status' => 'skipped', 'reason' => 'no_users'],
        ]);

    Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$notification->idempotency_key]);
});

it('200 com Idempotency-Replayed é sucesso', function () {
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification(), 200, ['Idempotency-Replayed' => 'true'])]);
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::ACCEPTED);
});

it('429 volta para a fila depois do Retry-After, com a mesma chave', function () {
    Http::fake([NOTIFICATION_URL => Http::response(['message' => 'Limite.'], 429, ['Retry-After' => '7200'])]);
    $notification = pendingNotification();

    // O `Retry-After` vence o `backoff()` da primeira tentativa (60 s).
    runNotificationJob($notification)->assertReleased(7200);

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::PENDING);
    Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key') === [$notification->idempotency_key]);
});

it('5xx volta para a fila pelo backoff, e a tentativa seguinte leva a mesma chave', function () {
    Http::fakeSequence(NOTIFICATION_URL)
        ->push(['message' => 'Erro.'], 500)
        ->push(sentNotification(), 201);
    $notification = pendingNotification();

    runNotificationJob($notification, attempt: 2)->assertReleased(300);
    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($notification->fresh()->last_error)->toContain('500');

    runNotificationJob($notification, attempt: 3)->assertNotReleased();
    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::ACCEPTED)
        ->and($notification->fresh()->last_error)->toBeNull();

    Http::assertSentCount(2);
    $keys = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->header('Idempotency-Key'))->unique()->values()->all();
    expect($keys)->toBe([[$notification->idempotency_key]]);
});

it('falha de transporte volta para a fila pelo backoff', function () {
    Http::fake([NOTIFICATION_URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
    $notification = pendingNotification();

    runNotificationJob($notification)->assertReleased(60);

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($notification->fresh()->last_error)->toContain('timed out');
});

it('2xx sem o disparo no corpo volta para a fila, sem gravar aviso aceito', function () {
    Http::fake([NOTIFICATION_URL => Http::response('<html>borda</html>', 200)]);
    $notification = pendingNotification();

    runNotificationJob($notification)->assertReleased(60);

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($notification->fresh()->spelt_notification_id)->toBeNull();
});

it('201 com canal enqueue_failed volta para a fila e, esgotadas as tentativas, grava a falha', function () {
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification([
        ['channel' => 'email', 'status' => 'failed', 'reason' => 'enqueue_failed'],
    ]), 201)]);
    Log::spy();
    $notification = pendingNotification();

    runNotificationJob($notification)->assertReleased(60);

    $fresh = $notification->fresh();
    expect($fresh->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($fresh->spelt_notification_id)->toBe('01KBW3J8Y5N6M2Q4R7T9V1X3ZA')
        ->and($fresh->last_error)->toBe('Canal não enfileirado no Spelt (enqueue_failed): email');

    // Se o teto vier pela fila (`MaxAttemptsExceededException`), a causa gravada é a da
    // última tentativa, não a frase genérica do teto.
    (new ProductNotificationJob($notification->id))->failed(new MaxAttemptsExceededException('max attempts'));

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::FAILED)
        ->and($notification->fresh()->last_error)->toContain('enqueue_failed');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'todas as tentativas'));
});

it('canal failed sem enqueue_failed é entrega que falhou no provedor: aceito, sem repetir', function () {
    // O replay devolveria o mesmo `failed`, e repetir só gastaria as tentativas para
    // terminar em FAILED um aviso que o Spelt aceitou.
    Http::fake([NOTIFICATION_URL => Http::response(sentNotification([
        ['channel' => 'email', 'status' => 'failed', 'reason' => null],
        ['channel' => 'in_app', 'status' => 'sent', 'reason' => null],
    ]), 200, ['Idempotency-Replayed' => 'true'])]);
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::ACCEPTED)
        ->and($notification->fresh()->channels[0])->toBe(['channel' => 'email', 'status' => 'failed', 'reason' => null]);
});

it('na última tentativa, falha na hora em vez de voltar para a fila', function () {
    Http::fake([NOTIFICATION_URL => Http::response(['message' => 'Indisponível.'], 503)]);
    $notification = pendingNotification();

    $job = runNotificationJob($notification, attempt: (new ProductNotificationJob(1))->tries);

    $job->assertNotReleased();
    $job->assertFailed();

    // A fila chama `failed()` sem exceção quando o próprio job desiste.
    $job->failed(null);

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::FAILED)
        ->and($notification->fresh()->last_error)->toContain('503');
});

it('quando outra exceção encerra o job, é ela que fica gravada', function () {
    $notification = pendingNotification(['last_error' => 'Spelt respondeu 503 em POST …']);

    (new ProductNotificationJob($notification->id))->failed(new RuntimeException('Lock wait timeout exceeded'));

    expect($notification->fresh()->last_error)->toBe('Lock wait timeout exceeded');
});

it('integração sem configuração no worker repete, em vez de recusar para sempre', function () {
    // A env falta numa janela de deploy; recusa é final e nada reenviaria o fato.
    config(['services.spelt.api_key' => '']);
    Http::fake();
    $notification = pendingNotification();

    runNotificationJob($notification)->assertReleased(60);

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::PENDING)
        ->and($notification->fresh()->attempts)->toBe(0)
        ->and($notification->fresh()->last_error)->toContain('não configurada');
    Http::assertNothingSent();
});

it('o 422 não se repete e leva o campo recusado para a mensagem gravada', function () {
    Http::fake([NOTIFICATION_URL => Http::response([
        'message' => 'Erro de validação.',
        'errors' => ['data.help_url' => ['O link precisa começar com https://.']],
    ], 422)]);
    Log::spy();
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::REFUSED)
        ->and($notification->fresh()->refusal_code)->toBe('422')
        ->and($notification->fresh()->last_error)->toContain('data.help_url')->toContain('https://');

    // Recusa é final: a fila que retirar o job de novo não chama o Spelt.
    runNotificationJob($notification, attempt: 2)->assertNotReleased();
    Http::assertSentCount(1);
});

it('recusa definitiva não repete, grava o code e alerta', function (int $status, array $body, string $code) {
    Http::fake([NOTIFICATION_URL => Http::response($body, $status)]);
    Log::spy();
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    $fresh = $notification->fresh();
    expect($fresh->status)->toBe(ProductNotificationStatus::REFUSED)
        ->and($fresh->refusal_code)->toBe($code)
        ->and($fresh->spelt_notification_id)->toBeNull();

    Http::assertSentCount(1);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'recusado pelo Spelt') && $context['code'] === $code);
})->with([
    'aviso desligado no Spelt' => [400, ['message' => 'Notificação inativa.', 'code' => 'notification_inactive'], 'notification_inactive'],
    'aviso apagado no Spelt' => [404, ['message' => 'Notificação não encontrada.', 'code' => 'notification_not_found'], 'notification_not_found'],
    'chave sem papel' => [403, ['message' => 'Sem permissão.', 'code' => 'key_role_denied'], 'key_role_denied'],
    'chave inválida, sem code' => [401, ['message' => 'Unauthenticated.'], '401'],
]);

it('com a emissão desligada, o fato fica e o Spelt não é chamado', function () {
    config(['services.spelt.notifications.enabled' => false]);
    Http::fake();
    $notification = pendingNotification();

    runNotificationJob($notification)->assertNotReleased();

    expect($notification->fresh()->status)->toBe(ProductNotificationStatus::DISABLED)
        ->and($notification->fresh()->attempts)->toBe(0);
    Http::assertNothingSent();
});

it('a emissão vem desligada por padrão', function () {
    expect((require base_path('config/services.php'))['spelt']['notifications']['enabled'])->toBeFalse();
});

it('aviso já resolvido não chama o Spelt de novo', function () {
    Http::fake();
    $notification = pendingNotification(['status' => ProductNotificationStatus::ACCEPTED]);

    runNotificationJob($notification)->assertNotReleased();

    Http::assertNothingSent();
});

it('o teto de tentativas existe, o backoff anda junto e o timeout cabe na cascata da fila', function () {
    $job = new ProductNotificationJob(1);

    expect($job->tries)->toBe(6)
        ->and($job->tries)->toBe(count($job->backoff()) + 1)
        ->and($job->timeout)->toBeLessThan((int) config('horizon.defaults.supervisor-1.timeout'))
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

it('a fila do job é observada pelo Horizon', function () {
    $job = new ProductNotificationJob(1);

    expect($job->connection)->toBe('redis')
        ->and($job->queue)->not->toBeEmpty()
        ->and(config('horizon.defaults.supervisor-1.queue'))->toContain($job->queue);
});

it('os avisos saem na eliminação de dados da conta', function () {
    expect(app(AccountPurgeService::class)->purgedTables())->toContain('spelt_product_notifications');
});
