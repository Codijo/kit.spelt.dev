<?php

use App\Contracts\Storage\BucketInterface;
use App\Enums\Type\Core\UserRole;
use App\Events\File\AttachmentDeleted;
use App\Events\File\AttachmentStored;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use App\Models\File\Attachment;
use App\Services\File\AttachmentCatalog;
use App\Services\File\AttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Tests\Support\Storage\InMemoryBucket;

/**
 * O módulo de Anexos do kit.
 *
 * O kit não tem entidade de produto para receber arquivo, então o catálogo real é vazio. A suíte injeta usos de
 * mentira (`AttachmentCatalog::fake`) sobre os models que o kit tem, e o bucket é o `InMemoryBucket`: é o que garante
 * que quem copiar o kit recebe uma máquina que funciona, e não só arquivos.
 */
const ATT_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    $this->bucket = InMemoryBucket::fake();

    AttachmentCatalog::fake([
        // Privado, vários por dono: o caso do PDF no Negócio.
        'document' => [
            'label' => 'Documentos', 'model' => User::class, 'public' => false,
            'max_files' => 2, 'max_kilobytes' => 200, 'extensions' => ['pdf', 'png'],
        ],
        // Público, um por dono, o novo tira o antigo: avatar, logo.
        'avatar' => [
            'label' => 'Foto', 'model' => User::class, 'public' => true,
            'max_files' => 1, 'replace' => true, 'max_kilobytes' => 200, 'extensions' => ['png', 'jpg'],
        ],
        // Da conta, só de quem a administra.
        'contract' => [
            'label' => 'Contrato', 'model' => Account::class, 'public' => false, 'admin_only' => true,
            'max_files' => 1, 'max_kilobytes' => 200, 'extensions' => ['pdf'],
        ],
    ]);

    $this->account = Account::factory()->create();
    Subscription::create(['account_id' => $this->account->id, 'status' => 'active', 'has_access' => true]);
    $this->user = User::factory()->create(['account_id' => $this->account->id]);
    $this->actingAs($this->user, 'api');
});

afterEach(fn () => AttachmentCatalog::restore());

function attPdf(string $name = 'proposta.pdf', int $kilobytes = 120): UploadedFile
{
    return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
}

function attPng(string $name = 'foto.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode(ATT_PNG));
}

/** Envia pela API um arquivo do uso, para o dono (por padrão, o usuário autenticado). */
function attSend(string $type, UploadedFile $file, ?string $ownerId = null)
{
    return test()->post('/api/file/attachments', [
        'type' => $type, 'id' => $ownerId ?? test()->user->id, 'file' => $file,
    ], ['Accept' => 'application/json']);
}

it('o catálogo nasce vazio: o kit traz a máquina, o produto traz os usos', function () {
    AttachmentCatalog::restore();

    expect(AttachmentCatalog::all())->toBe([]);
});

it('os usos de exemplo só existem em local: produção não ganha uso que ninguém declarou', function (string $environment, array $expected) {
    AttachmentCatalog::restore();
    app()->detectEnvironment(fn () => $environment);

    expect(array_keys(AttachmentCatalog::all()))->toBe($expected);
})->with([
    'local' => ['local', ['example_document', 'example_avatar', 'example_contract']],
    'production' => ['production', []],
]);

// ─── Envio ──────────────────────────────────────────────────────────────────

it('enviar grava o objeto privado no bucket e a linha, com a chave levando id e nunca o nome', function () {
    $response = attSend('document', attPdf('Proposta João & Cia (final).pdf'))->assertCreated();

    $attachment = Attachment::sole();
    $expected = "private/attachments/{$this->account->id}/document/{$this->user->id}/{$attachment->id}.pdf";

    expect($attachment->path)->toBe($expected)
        ->and($attachment->path)->not->toContain('Proposta')
        ->and($this->bucket->keys())->toBe([$expected])
        ->and($this->bucket->acl($expected))->toBe('private')
        ->and($attachment->account_id)->toBe($this->account->id)
        ->and($attachment->user_id)->toBe($this->user->id)
        ->and($attachment->checksum)->toBe(hash('sha256', $this->bucket->body($expected)))
        ->and($response->json('data.name'))->toBe('Proposta João & Cia (final).pdf')
        ->and($response->json('data.uploaded_by'))->toBe($this->user->name)
        // O privado não tem URL: só sai pela rota de download.
        ->and($response->json('data.url'))->toBeNull()
        ->and($attachment->url)->toBeNull();
});

it('uso público grava sob public/, com ACL pública, e devolve a URL gravada', function () {
    $response = attSend('avatar', attPng())->assertCreated();

    $attachment = Attachment::sole();

    expect($attachment->path)->toStartWith(BucketInterface::PUBLIC_PREFIX.AttachmentService::ROOT)
        ->and($this->bucket->acl($attachment->path))->toBe('public-read')
        ->and($attachment->is_public)->toBeTrue()
        ->and($response->json('data.url'))->toBe($this->bucket->url($attachment->path));
});

it('uso público que declara extensão fora da lista de imagem é erro de catálogo', function () {
    AttachmentCatalog::fake(['manual' => ['label' => 'Manual', 'model' => User::class, 'public' => true, 'extensions' => ['pdf']]]);

    AttachmentCatalog::get('manual');
})->throws(LogicException::class, 'só aceita imagem');

it('recusa o que o uso não aceita, sem gravar nada', function (UploadedFile $file, string $message) {
    attSend('document', $file)
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', $message);

    expect(Attachment::count())->toBe(0)
        ->and($this->bucket->keys())->toBe([]);
})->with([
    'extensão fora da lista' => [fn () => UploadedFile::fake()->create('planilha.xlsx', 10), 'Esse tipo de arquivo não é aceito aqui. Envie: pdf, png.'],
    'executável renomeado para pdf' => [fn () => UploadedFile::fake()->create('fatura.pdf', 10, 'application/x-msdownload'), 'Esse tipo de arquivo não é aceito aqui. Envie: pdf, png.'],
    'acima do tamanho' => [fn () => attPdf('grande.pdf', 300), 'O arquivo passa do limite de 0,2 MB.'],
]);

it('recusa uso fora do catálogo', function () {
    attSend('qualquer', attPdf())->assertStatus(422)->assertJsonValidationErrors('type');
});

it('no limite por dono, recusa com mensagem e não deixa objeto no bucket', function () {
    attSend('document', attPdf('a.pdf'))->assertCreated();
    attSend('document', attPdf('b.pdf'))->assertCreated();

    attSend('document', attPdf('c.pdf'))
        ->assertStatus(400)
        ->assertJsonPath('message', 'O limite aqui é de 2 arquivos. Exclua um antes de enviar outro.');

    expect(Attachment::count())->toBe(2)
        ->and($this->bucket->keys())->toHaveCount(2);
});

it('com replace, o envio novo tira o antigo: a linha e o objeto', function () {
    attSend('avatar', attPng('antiga.png'))->assertCreated();
    $old = Attachment::sole();

    attSend('avatar', attPng('nova.png'))->assertCreated();

    $current = Attachment::sole();

    expect($current->id)->not->toBe($old->id)
        ->and($current->name)->toBe('nova.png')
        ->and($this->bucket->keys())->toBe([$current->path]);
});

it('provedor recusando o envio vira mensagem para o cliente, sem linha e sem a resposta crua', function () {
    $this->bucket->failNextPut('Error executing "PutObject"; <Error><Code>SignatureDoesNotMatch</Code></Error>');

    attSend('document', attPdf())
        ->assertStatus(400)
        ->assertJsonPath('message', 'Não foi possível guardar o arquivo agora. Tente de novo em instantes.');

    expect(Attachment::count())->toBe(0);
});

it('linha que não grava leva o objeto junto: nada fica no bucket sem dono', function () {
    // O banco falha depois de o objeto já estar no bucket: é a falha no meio do caminho.
    Attachment::saving(fn () => throw new RuntimeException('banco fora do ar'));

    try {
        attSend('document', attPdf())->assertStatus(500);
    } finally {
        Attachment::flushEventListeners();
    }

    expect(Attachment::count())->toBe(0)
        ->and($this->bucket->keys())->toBe([]);
});

// ─── Storage desligado ──────────────────────────────────────────────────────

it('sem STORAGE_* a listagem responde desabilitado com o motivo e o envio é recusado, sem erro', function () {
    config(['storage.bucket' => null]);

    $this->getJson("/api/file/attachments?type=document&id={$this->user->id}")
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.disabled_reason', AttachmentService::DISABLED_MESSAGE)
        ->assertJsonPath('data.items', []);

    attSend('document', attPdf())->assertStatus(400)->assertJsonPath('message', AttachmentService::DISABLED_MESSAGE);
});

// ─── Listagem, download e exclusão ──────────────────────────────────────────

it('lista os arquivos do dono com os limites do uso', function () {
    attSend('document', attPdf('a.pdf'))->assertCreated();
    attSend('avatar', attPng())->assertCreated();

    $this->getJson("/api/file/attachments?type=document&id={$this->user->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.name', 'a.pdf')
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.can_manage', true)
        ->assertJsonPath('data.limits.max_files', 2)
        ->assertJsonPath('data.limits.extensions', ['pdf', 'png']);
});

it('o download entrega o conteúdo com o nome original', function () {
    attSend('document', attPng('recibo.png'))->assertCreated();
    $attachment = Attachment::sole();

    $response = $this->get("/api/file/attachments/{$attachment->id}/download")->assertOk();

    expect($response->streamedContent())->toBe(base64_decode(ATT_PNG))
        ->and($response->headers->get('content-disposition'))->toContain('recibo.png');
});

it('linha sem objeto no bucket responde 410, não 500', function () {
    attSend('document', attPdf())->assertCreated();
    $attachment = Attachment::sole();
    $this->bucket->deleteObject('test-bucket', $attachment->path);

    $this->getJson("/api/file/attachments/{$attachment->id}/download")->assertStatus(410);
});

it('excluir tira a linha e o objeto', function () {
    attSend('document', attPdf())->assertCreated();

    $this->deleteJson('/api/file/attachments/'.Attachment::sole()->id)->assertOk();

    expect(Attachment::count())->toBe(0)
        ->and($this->bucket->keys())->toBe([]);
});

// ─── Isolamento entre contas ────────────────────────────────────────────────

it('dono de outra conta responde 404, e arquivo de outra conta não baixa nem sai', function () {
    $otherAccount = Account::factory()->create();
    $otherUser = User::factory()->create(['account_id' => $otherAccount->id]);

    // O id de um registro de outra conta, enviado por quem está nesta.
    attSend('document', attPdf(), $otherUser->id)->assertNotFound();
    $this->getJson("/api/file/attachments?type=document&id={$otherUser->id}")->assertNotFound();
    $this->getJson("/api/file/attachments?type=contract&id={$otherAccount->id}")->assertNotFound();

    $theirs = app(AttachmentService::class)->store('document', $otherUser, attPdf('deles.pdf'));

    $this->getJson("/api/file/attachments/{$theirs->id}/download")->assertForbidden();
    $this->deleteJson("/api/file/attachments/{$theirs->id}")->assertForbidden();

    expect(Attachment::whereKey($theirs->id)->exists())->toBeTrue()
        ->and($this->bucket->has($theirs->path))->toBeTrue();
});

it('uso admin_only: quem opera lê, e só quem administra envia e exclui', function () {
    attSend('contract', attPdf(), $this->account->id)->assertCreated();
    $contract = Attachment::sole();

    $operator = User::factory()->role(UserRole::MARKETING)->create(['account_id' => $this->account->id]);
    $this->actingAs($operator, 'api');

    $this->getJson("/api/file/attachments?type=contract&id={$this->account->id}")
        ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.can_manage', false);
    $this->get("/api/file/attachments/{$contract->id}/download")->assertOk();

    attSend('contract', attPdf(), $this->account->id)->assertForbidden();
    $this->deleteJson("/api/file/attachments/{$contract->id}")->assertForbidden();

    expect(Attachment::count())->toBe(1);
});

// ─── Limpeza ────────────────────────────────────────────────────────────────

it('apagar o dono pelo service leva os arquivos dele, de todo uso', function () {
    attSend('document', attPdf())->assertCreated();
    attSend('avatar', attPng())->assertCreated();

    expect(app(AttachmentService::class)->deleteFor($this->user))->toBe(2)
        ->and(Attachment::count())->toBe(0)
        ->and($this->bucket->keys())->toBe([]);
});

it('attachment:purge recolhe o objeto sem linha com mais de uma hora e a linha cujo dono sumiu', function () {
    $root = BucketInterface::PRIVATE_PREFIX.AttachmentService::ROOT;

    // Fica: arquivo com linha e dono.
    attSend('document', attPdf('fica.pdf'))->assertCreated();
    $kept = Attachment::sole();

    // Sai: linha cujo dono foi apagado direto no banco, sem passar pelo deleteFor().
    $gone = User::factory()->create(['account_id' => $this->account->id]);
    $ownerless = app(AttachmentService::class)->store('document', $gone, attPdf('sem-dono.pdf'));
    $gone->delete();

    // Sai: objeto sem linha, antigo. Fica: objeto sem linha, recém-gravado (pode ser um envio em andamento).
    $this->bucket->plant("{$root}{$this->account->id}/document/x/orfao-antigo.pdf", 'x', now()->subHours(2)->toDateTimeImmutable());
    $this->bucket->plant("{$root}{$this->account->id}/document/x/orfao-recente.pdf", 'x', now()->subMinutes(5)->toDateTimeImmutable());
    // Fica: o que o produto grava no bucket fora da raiz do módulo.
    $this->bucket->plant('private/media/video.mp4', 'x', now()->subDays(30)->toDateTimeImmutable());

    $this->artisan('attachment:purge', ['--dry-run' => true])
        ->expectsOutputToContain('Seriam apagados: 1 anexo(s) sem dono e 1 objeto(s) órfão(s).')
        ->assertSuccessful();

    expect($this->bucket->keys())->toHaveCount(5);

    $this->artisan('attachment:purge')
        ->expectsOutputToContain('Apagados: 1 anexo(s) sem dono e 1 objeto(s) órfão(s).')
        ->assertSuccessful();

    expect(Attachment::pluck('id')->all())->toBe([$kept->id])
        ->and($this->bucket->has($ownerless->path))->toBeFalse()
        ->and($this->bucket->keys())->toEqualCanonicalizing([
            $kept->path,
            "{$root}{$this->account->id}/document/x/orfao-recente.pdf",
            'private/media/video.mp4',
        ]);
});

it('uso que saiu do catálogo não tem os arquivos apagados pela limpeza: só avisa', function () {
    attSend('document', attPdf())->assertCreated();
    $attachment = Attachment::sole();

    AttachmentCatalog::fake(['avatar' => ['label' => 'Foto', 'model' => User::class, 'public' => true, 'extensions' => ['png']]]);

    $this->artisan('attachment:purge')
        ->expectsOutputToContain('1 anexo(s) de uso que não está mais no AttachmentCatalog')
        ->assertSuccessful();

    expect(Attachment::count())->toBe(1)
        ->and($this->bucket->has($attachment->path))->toBeTrue();
});

it('attachment:purge sem storage configurado sai sem fazer nada', function () {
    config(['storage.bucket' => null]);

    $this->artisan('attachment:purge')->expectsOutputToContain('nada a limpar')->assertSuccessful();
});

// ─── O aviso para o produto ─────────────────────────────────────────────────

it('enviar, trocar e excluir avisam o produto, com o arquivo e quem fez', function () {
    $heard = [];
    Event::listen(AttachmentStored::class, function (AttachmentStored $e) use (&$heard) {
        $heard[] = ['stored', $e->attachment->name, $e->actor?->id];
    });
    Event::listen(AttachmentDeleted::class, function (AttachmentDeleted $e) use (&$heard) {
        $heard[] = ['deleted', $e->attachment->name, $e->actor?->id];
    });

    attSend('avatar', attPng('antiga.png'))->assertCreated();
    attSend('avatar', attPng('nova.png'))->assertCreated();
    $this->deleteJson('/api/file/attachments/'.Attachment::sole()->id)->assertOk();

    expect($heard)->toBe([
        ['stored', 'antiga.png', $this->user->id],
        ['deleted', 'antiga.png', $this->user->id],
        ['stored', 'nova.png', $this->user->id],
        ['deleted', 'nova.png', $this->user->id],
    ]);
});

it('o ouvinte que falha desfaz o envio e a exclusão: nem linha, nem objeto fora do lugar', function () {
    attSend('document', attPdf())->assertCreated();
    $kept = Attachment::sole();

    Event::listen([AttachmentStored::class, AttachmentDeleted::class], fn () => throw new RuntimeException('histórico fora'));

    attSend('document', attPdf('outra.pdf'))->assertStatus(500);
    $this->deleteJson("/api/file/attachments/{$kept->id}")->assertStatus(500);

    expect(Attachment::sole()->id)->toBe($kept->id)
        ->and($this->bucket->keys())->toBe([$kept->path]);
});
