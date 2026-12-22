<?php

namespace App\Events\File;

use App\Models\Core\Account\User;
use App\Models\File\Attachment;

/**
 * Um arquivo saiu: exclusão, troca pelo novo (`replace`), dono apagado ou limpeza.
 *
 * Mesma transação da exclusão da linha, como o `AttachmentStored`. `$actor` nulo é o sistema. ⚠️ O dono pode não
 * existir mais (`deleteFor()`, `attachment:purge`): o ouvinte confere antes de gravar nele. A eliminação da conta
 * apaga as linhas em lote e não passa por aqui.
 */
class AttachmentDeleted
{
    public function __construct(
        public readonly Attachment $attachment,
        public readonly ?User $actor = null,
    ) {}
}
