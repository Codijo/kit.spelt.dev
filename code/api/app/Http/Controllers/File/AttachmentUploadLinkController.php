<?php

namespace App\Http\Controllers\File;

use App\Http\Controllers\Controller;
use App\Services\File\AttachmentException;
use App\Services\File\AttachmentUploadLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Recebe o arquivo no endereço de uso único do `AttachmentUploadLinkService`: `PUT` com o conteúdo cru no corpo, sem
 * credencial. Quem autoriza é o token da URL.
 *
 * O kit só traz o recebimento. Quem cria o endereço é o controller do produto, que confere quem pode enviar ali.
 */
class AttachmentUploadLinkController extends Controller
{
    public function __construct(private readonly AttachmentUploadLinkService $links) {}

    public function update(Request $request, string $token): JsonResponse
    {
        $link = $this->links->consume($token);

        if ($link === null) {
            return $this->fail('Este endereço de envio não vale mais: ele serve para um arquivo só, por '.AttachmentUploadLinkService::TTL_MINUTES.' minutos. Peça outro.', 404);
        }

        // O envio age em nome de quem pediu o endereço: é o que põe a chamada no registro do Marco Civil.
        Auth::guard('api')->setUser($link['user']);

        try {
            $attachment = $this->links->receive($link, $request->getContent(true));
        } catch (AttachmentException $e) {
            return $this->fail($e->getMessage());
        }

        if ($attachment === null) {
            return $this->notFound();
        }

        return $this->created([
            ...$attachment->load('user')->toApi(),
            // Quem enviou compara com o arquivo de origem, sem precisar baixar de volta.
            'checksum' => $attachment->checksum,
        ]);
    }
}
