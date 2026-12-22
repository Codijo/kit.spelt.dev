<?php

namespace App\Events\File;

use App\Models\Core\Account\User;
use App\Models\File\Attachment;

/**
 * Um arquivo entrou, por qualquer caminho (a tela, a API do produto).
 *
 * Sai DENTRO da transação do `AttachmentService::store()`: o que o produto grava ao ouvir (o histórico do registro)
 * entra ou falha junto com a linha. Por isso o ouvinte é síncrono e só escreve no banco.
 */
class AttachmentStored
{
    public function __construct(
        public readonly Attachment $attachment,
        public readonly ?User $actor = null,
    ) {}
}
