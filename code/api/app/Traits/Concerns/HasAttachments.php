<?php

namespace App\Traits\Concerns;

use App\Models\File\Attachment;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Trait HasAttachments
 *
 * Para o model que é dono de arquivo (o `model` de uma entrada do `AttachmentCatalog`). Dá só a relação: enviar e
 * excluir passam pelo `AttachmentService`, e apagar o dono chama `AttachmentService::deleteFor($dono)` no service que
 * o apaga. Não há hook de `deleting` aqui de propósito: arquivo sumindo do bucket porque um model foi apagado num
 * seed ou num teste é efeito que ninguém vê no código que o causou.
 */
trait HasAttachments
{
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
