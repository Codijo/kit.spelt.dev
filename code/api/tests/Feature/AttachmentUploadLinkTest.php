<?php

use App\Enums\Type\Core\UserRole;
use App\Models\Billing\Subscription;
use App\Models\Core\Account\AccessLog;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use App\Models\File\Attachment;
use App\Services\File\AttachmentCatalog;
use App\Services\File\AttachmentException;
use App\Services\File\AttachmentService;
use App\Services\File\AttachmentUploadLinkService;
use Tests\Support\Storage\InMemoryBucket;

/** O envio por endereço de uso único, com usos de mentira. O que o arquivo pode ser está no AttachmentTest. */
const UPLOAD_LINK_PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

beforeEach(function () {
    $this->bucket = InMemoryBucket::fake();

    AttachmentCatalog::fake([
        'document' => [
            'label' => 'Documentos', 'model' => User::class, 'public' => false,
            'max_files' => 2, 'max_kilobytes' => 10, 'extensions' => ['pdf'],
        ],
        'contract' => [
            'label' => 'Contrato', 'model' => Account::class, 'public' => false, 'admin_only' => true,
            'max_files' => 1, 'max_kilobytes' => 10, 'extensions' => ['pdf'],
        ],
    ]);

    $this->account = Account::factory()->create();
    Subscription::create(['account_id' => $this->account->id, 'status' => 'active', 'has_access' => true]);
    $this->user = User::factory()->create(['account_id' => $this->account->id]);
    $this->links = app(AttachmentUploadLinkService::class);
});

afterEach(function () {
    AttachmentCatalog::restore();
    AttachmentUploadLinkService::authorizeUsing(null);
});

function uploadLink(array $context = [], string $name = 'Proposta ação.pdf'): string
{
    return test()->links->create('document', test()->user, test()->user, $name, $context)['token'];
}

function putToLink(string $token, string $body = UPLOAD_LINK_PDF)
{
    return test()->call('PUT', "/api/file/uploads/{$token}", [], [], [], ['HTTP_ACCEPT' => 'application/json'], $body);
}

it('guarda o arquivo no dono do pedido, em nome de quem pediu, e devolve o checksum', function () {
    putToLink(uploadLink())
        ->assertCreated()
        ->assertJsonPath('data.name', 'Proposta ação.pdf')
        ->assertJsonPath('data.uploaded_by', $this->user->name)
        ->assertJsonPath('data.checksum', hash('sha256', UPLOAD_LINK_PDF))
        ->assertJsonPath('data.url', null);

    $attachment = Attachment::sole();

    expect($attachment->attachable_id)->toBe($this->user->id)
        ->and($attachment->account_id)->toBe($this->account->id)
        ->and($this->bucket->body($attachment->path))->toBe(UPLOAD_LINK_PDF)
        ->and(AccessLog::where('user_id', $this->user->id)->count())->toBe(1);
});

it('o endereço vale uma tentativa, mesmo recusada, e vence em 10 minutos', function () {
    $used = uploadLink();
    putToLink($used)->assertCreated();
    putToLink($used)->assertNotFound();

    $refused = uploadLink();
    putToLink($refused, 'texto, não PDF')->assertStatus(422)->assertJsonValidationErrors('file');
    putToLink($refused)->assertNotFound();

    $expired = uploadLink();
    $this->travel(AttachmentUploadLinkService::TTL_MINUTES + 1)->minutes();
    putToLink($expired)->assertNotFound();
    putToLink(str_repeat('a', 64))->assertNotFound();

    expect(Attachment::count())->toBe(1);
});

it('aplica o tamanho e o limite por dono do uso, e recusa o corpo vazio', function () {
    putToLink(uploadLink(), UPLOAD_LINK_PDF.str_repeat('0', 11 * 1024))->assertStatus(422);
    putToLink(uploadLink(), '')->assertStatus(400);

    putToLink(uploadLink())->assertCreated();
    putToLink(uploadLink())->assertCreated();
    putToLink(uploadLink())->assertStatus(400);

    expect(Attachment::count())->toBe(2)->and($this->bucket->keys())->toHaveCount(2);
});

it('quem perde o acesso entre o pedido e o envio não envia', function (Closure $change) {
    $token = uploadLink();
    $change($this);

    putToLink($token)->assertNotFound();

    expect(Attachment::count())->toBe(0)->and($this->bucket->keys())->toBe([]);
})->with([
    'usuário removido' => [fn ($test) => $test->user->delete()],
    'assinatura sem acesso' => [fn ($test) => Subscription::where('account_id', $test->account->id)->update(['has_access' => false])],
]);

it('o uso só de quem administra confere o papel no envio', function () {
    $admin = User::factory()->role(UserRole::ADMIN)->create(['account_id' => $this->account->id]);
    $token = $this->links->create('contract', $this->account, $admin, 'contrato.pdf')['token'];
    $admin->update(['role' => null]);

    putToLink($token)->assertNotFound();
});

it('a conferência do produto recebe o contexto do pedido e pode recusar', function () {
    AttachmentUploadLinkService::authorizeUsing(fn (array $context, User $user) => $context['connection'] === 'ativa');

    putToLink(uploadLink(['connection' => 'ativa']))->assertCreated();
    putToLink(uploadLink(['connection' => 'revogada']))->assertNotFound();
});

it('não cria endereço para extensão fora do uso nem sem bucket', function () {
    expect(fn () => uploadLink(name: 'planilha.xlsx'))->toThrow(AttachmentException::class, 'Envie: pdf.');

    config(['storage.bucket' => null]);
    expect(fn () => uploadLink())->toThrow(AttachmentException::class, AttachmentService::DISABLED_MESSAGE);
});
