<?php

namespace App\Http\Controllers\Dev;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * DEV-only. A tela de exemplo do cartão de anexos (`<x-shared.attachments>`).
 *
 * O kit não tem entidade de produto para hospedar o cartão, então esta tela existe para ele
 * ser visto e testado: recebe o uso (`type`, uma entrada do AttachmentCatalog na API) e o
 * dono (`id`) pela URL. Responde 404 fora de `local`, como o `/auth/dev-login`; `testing`
 * entra para a suíte de fumaça cobri-la junto das outras telas.
 *
 * Num produto derivado, apague a rota e a pasta `web/dev` quando a primeira tela de verdade
 * usar o cartão.
 */
class AttachmentsDemoController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless(app()->environment(['local', 'testing']), 404);

        // Os dois valores vão parar dentro de expressões Alpine no HTML. Chave de catálogo e
        // id (ULID, UUID ou inteiro) só têm estes caracteres; o resto é descartado.
        $clean = fn (string $key) => (string) preg_replace('/[^A-Za-z0-9_-]/', '', (string) $request->query($key, ''));

        return view('web.dev.attachments', [
            'type' => $clean('type'),
            'ownerId' => $clean('id'),
        ]);
    }
}
