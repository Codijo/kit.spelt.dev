<?php

use App\Jobs\Core\Account\PurgeAccountJob;
use App\Models\Ai\AiUsageLog;
use App\Models\Billing\CreditLedger;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use App\Models\Export\Export;
use App\Models\File\Attachment;
use App\Services\Billing\CreditService;
use App\Services\Core\Account\AccountPurgeService;
use App\Services\Export\ExportCatalog;
use App\Services\File\AttachmentCatalog;
use App\Services\File\AttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Export\StubExporter;
use Tests\Support\Storage\InMemoryBucket;

/**
 * Eliminação dos dados de uso depois do cancelamento. O prazo é configurável
 * (`account.purge.retention_days`, 90 por padrão). A conta fica, para o cliente poder voltar; tudo
 * o que ele criou sai; o ledger fica, zerado.
 */
beforeEach(function () {
    Storage::fake(ExportCatalog::DISK);
    ExportCatalog::fake([
        'stub' => ['label' => 'Usuários', 'exporter' => StubExporter::class, 'formats' => ExportCatalog::FORMATS, 'ttl_days' => 7],
    ]);

    $this->bucket = InMemoryBucket::fake();
    AttachmentCatalog::fake([
        'document' => ['label' => 'Documentos', 'model' => User::class, 'public' => false, 'extensions' => ['pdf']],
        'avatar' => ['label' => 'Foto', 'model' => User::class, 'public' => true, 'extensions' => ['png']],
    ]);
});

afterEach(function () {
    ExportCatalog::restore();
    AttachmentCatalog::restore();
});

/** Uma conta com tudo o que o kit guarda de um cliente: usuário, token, exportação, anexos, log de IA e crédito. */
function usedAccount(): Account
{
    $account = Account::factory()->create();
    Subscription::create(['account_id' => $account->id, 'status' => 'active', 'has_access' => true]);
    $user = User::factory()->create(['account_id' => $account->id]);
    $user->createToken('platform');

    test()->actingAs($user, 'api');
    test()->postJson('/api/export/exports', ['type' => 'stub', 'format' => 'csv'])->assertCreated();

    // Um anexo privado e um público: os dois prefixos da conta no bucket.
    app(AttachmentService::class)->store('document', $user, UploadedFile::fake()->create('contrato.pdf', 10, 'application/pdf'), $user);
    app(AttachmentService::class)->store('avatar', $user, UploadedFile::fake()->create('foto.png', 10, 'image/png'), $user);

    AiUsageLog::create(['account_id' => $account->id, 'user_id' => $user->id, 'driver' => 'fake', 'provider' => 'fake', 'model' => 'fake', 'action' => 'test']);

    $credits = app(CreditService::class);
    $credits->grant($account, 10);
    $credits->consume($account, 1, 'generation:1');
    // O consumo já chegou ao Spelt: só assim a conta entra no prazo de eliminação.
    CreditLedger::where('account_id', $account->id)->update(['spelt_reported_at' => now()]);

    return $account->fresh();
}

function cancelledDaysAgo(Account $account, int $days): void
{
    Subscription::where('account_id', $account->id)->update([
        'status' => 'cancelled', 'has_access' => false, 'cancelled_at' => now()->subDays($days),
    ]);
}

function purgeOf(Account $account): array
{
    return app(AccountPurgeService::class)->purge($account->fresh());
}

it('91 dias depois do cancelamento, sai tudo o que o cliente criou; a conta, a assinatura e o ledger ficam', function () {
    $account = usedAccount();
    $other = usedAccount();
    $file = Export::where('account_id', $account->id)->value('file_path');
    $before = app(AccountPurgeService::class)->inventory($account);

    cancelledDaysAgo($account, 91);
    $result = purgeOf($account);

    expect($result['status'])->toBe('purged')
        // Cada tabela que tinha dado do cliente foi esvaziada, e a contagem bate com o inventário.
        ->and($result['removed'])->toBe($before)
        ->and(array_sum(app(AccountPurgeService::class)->inventory($account)))->toBe(0)
        ->and($before['exports'])->toBe(1)
        ->and($before['file_attachments'])->toBe(2)
        ->and($before['personal_access_tokens'])->toBe(1)
        ->and($before['ai_usage_logs'])->toBe(1)
        ->and($before['core_account_users'])->toBe(1)
        // O arquivo da exportação sai junto com a linha.
        ->and($file)->not->toBeNull()
        ->and(Storage::disk(ExportCatalog::DISK)->exists($file))->toBeFalse()
        // Os anexos saem do bucket pelos dois prefixos da conta, e os da outra conta ficam.
        ->and(collect($this->bucket->keys())->filter(fn (string $key) => str_contains($key, "/{$account->id}/"))->all())->toBe([])
        ->and($this->bucket->keys())->toEqualCanonicalizing(Attachment::where('account_id', $other->id)->pluck('path')->all())
        ->and($this->bucket->keys())->toHaveCount(2)
        // Fica: a conta (vínculo com o Spelt), a assinatura e o histórico de crédito, zerado.
        ->and(Account::find($account->id)->purged_at)->not->toBeNull()
        ->and(Subscription::where('account_id', $account->id)->exists())->toBeTrue()
        ->and(CreditLedger::where('account_id', $account->id)->count())->toBe(3)
        ->and(app(CreditService::class)->ledgerBalance($account))->toBe(0)
        // Isolamento: a outra conta não perde nada.
        ->and(array_sum(app(AccountPurgeService::class)->inventory($other)))->toBe(6)
        ->and(Storage::disk(ExportCatalog::DISK)->exists(Export::where('account_id', $other->id)->value('file_path')))->toBeTrue();
});

it('89 dias depois do cancelamento, nada sai', function () {
    $account = usedAccount();
    cancelledDaysAgo($account, 89);

    expect(purgeOf($account)['status'])->toBe('not_due')
        ->and(User::where('account_id', $account->id)->exists())->toBeTrue();
});

it('o prazo vem da configuração: cada produto ajusta para bater com os próprios Termos', function () {
    $account = usedAccount();
    cancelledDaysAgo($account, 31);

    expect(purgeOf($account)['status'])->toBe('not_due');

    config(['account.purge.retention_days' => 30]);

    expect(purgeOf($account)['status'])->toBe('purged');
});

it('prazo zero desliga a eliminação', function () {
    config(['account.purge.retention_days' => 0]);
    $account = usedAccount();
    cancelledDaysAgo($account, 400);

    expect(purgeOf($account)['status'])->toBe('not_due')
        ->and(app(AccountPurgeService::class)->dueAccounts())->toBeEmpty();

    $this->artisan('account:purge-cancelled')->expectsOutputToContain('Eliminação desligada')->assertSuccessful();
});

it('conta que voltou a ter acesso não é eliminada', function () {
    $account = usedAccount();
    cancelledDaysAgo($account, 91);
    Subscription::where('account_id', $account->id)->update(['status' => 'active', 'has_access' => true]);

    expect(purgeOf($account)['status'])->toBe('not_due');
});

it('rodar de novo não faz nada; cancelar de novo depois de voltar abre um novo prazo', function () {
    $account = usedAccount();
    cancelledDaysAgo($account, 91);
    purgeOf($account);

    expect(purgeOf($account)['status'])->toBe('not_due');

    // Voltou, usou e cancelou de novo: o cancelamento novo é posterior à eliminação anterior.
    $this->travel(200)->days();
    cancelledDaysAgo($account, 91);

    expect(purgeOf($account)['status'])->toBe('purged');
});

it('consumo de crédito ainda não enviado ao Spelt segura a eliminação', function () {
    $account = usedAccount();
    app(CreditService::class)->consume($account, 1, 'generation:pendente');
    cancelledDaysAgo($account, 91);

    expect(purgeOf($account)['status'])->toBe('pending_usage')
        ->and(User::where('account_id', $account->id)->exists())->toBeTrue();
});

it('o comando enfileira só as contas no prazo, e o dry-run não apaga nada', function () {
    Queue::fake();
    $due = usedAccount();
    $recent = usedAccount();
    cancelledDaysAgo($due, 91);
    cancelledDaysAgo($recent, 30);

    $this->artisan('account:purge-cancelled --dry-run')
        ->expectsOutputToContain('[DRY-RUN] 1 conta(s) no prazo')
        ->assertSuccessful();

    expect(User::where('account_id', $due->id)->exists())->toBeTrue();

    $this->artisan('account:purge-cancelled')->assertSuccessful();

    Queue::assertPushed(PurgeAccountJob::class, 1);
    Queue::assertPushed(PurgeAccountJob::class, fn (PurgeAccountJob $job) => $job->accountId === $due->id);
});

it('toda tabela com account_id é apagada ou está na lista do que fica', function () {
    // Tabela nova com dado da conta e fora do expurgo guardaria dado de ex-cliente em silêncio.
    // Tabela do produto entra no AccountPurgeService::productPlan(); o que fica, no KEPT_TABLES.
    $withAccount = collect(DB::select(
        'select table_name as name from information_schema.columns where table_schema = database() and column_name = ?',
        ['account_id'],
    ))->pluck('name')->all();

    $covered = collect(app(AccountPurgeService::class)->purgedTables())
        ->merge(AccountPurgeService::KEPT_TABLES);

    expect(collect($withAccount)->diff($covered)->values()->all())->toBe([]);
});
