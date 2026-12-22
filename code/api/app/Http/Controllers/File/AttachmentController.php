<?php

namespace App\Http\Controllers\File;

use App\Http\Controllers\Controller;
use App\Models\File\Attachment;
use App\Services\File\AttachmentCatalog;
use App\Services\File\AttachmentException;
use App\Services\File\AttachmentService;
use App\Traits\Core\Account\Authorization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Os arquivos de um dono (um Negócio, um Lead, a conta), para qualquer uso do `AttachmentCatalog`.
 *
 * ── Por que o download passa por aqui ─────────────────────────────────────
 *
 * O arquivo privado fica fechado no bucket, e esta rota confere a conta antes de entregar. Devolver a URL do bucket,
 * mesmo assinada, entrega o arquivo a quem receber o link enquanto ela valer, sem sessão e sem registro de acesso.
 *
 * ── Por que `type` e `id` vêm da tela ─────────────────────────────────────
 *
 * Um controller só serve todo uso: o `type` escolhe a entrada do catálogo (allowlist) e o `id` é procurado DENTRO da
 * conta (`AttachmentService::resolveOwner`). Dono de outra conta responde 404, como se não existisse.
 */
class AttachmentController extends Controller
{
    use Authorization;

    public function __construct(private readonly AttachmentService $attachments) {}

    public function index(Request $request): JsonResponse
    {
        [$type, $owner] = $this->ownerFrom($request);

        if ($owner === null) {
            return $this->notFound();
        }

        return $this->ok([
            'items' => $this->attachments->listFor($type, $owner)->map(fn (Attachment $a) => $a->toApi())->all(),
            'limits' => AttachmentCatalog::forUi($type),
            // A tela mostra o envio desabilitado com o motivo, em vez de esconder o cartão.
            'enabled' => AttachmentService::enabled(),
            'disabled_reason' => AttachmentService::enabled() ? null : AttachmentService::DISABLED_MESSAGE,
            'can_manage' => $this->canManage($request, $type),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file']);

        [$type, $owner] = $this->ownerFrom($request);

        if ($owner === null) {
            return $this->notFound();
        }

        if (! $this->canManage($request, $type)) {
            return $this->fail('Só quem administra a conta envia este arquivo.', 403);
        }

        try {
            $attachment = $this->attachments->store($type, $owner, $request->file('file'), $request->user());
        } catch (AttachmentException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->created($attachment->load('user')->toApi());
    }

    public function download(Attachment $attachment): StreamedResponse|JsonResponse
    {
        $this->ensureAccountOwnership($attachment);

        try {
            $stream = $this->attachments->stream($attachment);
        } catch (Throwable) {
            // Linha sem objeto (bucket limpo por fora, envs trocadas): para quem está do outro lado, a ação é enviar de novo.
            return $this->fail('Esse arquivo não está mais disponível. Envie-o de novo.', 410);
        }

        return response()->streamDownload(function () use ($stream) {
            while (! $stream->eof()) {
                echo $stream->read(65536);
            }
        }, $attachment->name, ['Content-Type' => $attachment->mime_type ?: 'application/octet-stream']);
    }

    public function destroy(Request $request, Attachment $attachment): JsonResponse
    {
        $this->ensureAccountOwnership($attachment);

        if (! $this->canManage($request, $attachment->type)) {
            return $this->fail('Só quem administra a conta exclui este arquivo.', 403);
        }

        $this->attachments->delete($attachment, $request->user());

        return $this->ok(['deleted' => true]);
    }

    /**
     * O uso e o dono pedidos, com o dono já dentro da conta.
     *
     * @return array{0: string, 1: ?\Illuminate\Database\Eloquent\Model}
     */
    private function ownerFrom(Request $request): array
    {
        $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys(AttachmentCatalog::all()))],
            'id' => 'required|string|max:36',
        ]);

        $type = $request->string('type')->toString();

        return [$type, $this->attachments->resolveOwner($type, $request->string('id')->toString(), $this->currentAccountId())];
    }

    private function canManage(Request $request, string $type): bool
    {
        return ! AttachmentCatalog::adminOnly($type) || $request->user()->isAdmin();
    }
}
