<?php

namespace App\Models\File;

use App\Models\Core\Account\User;
use App\Services\File\AttachmentCatalog;
use App\Traits\Concerns\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Um arquivo que o cliente enviou, e onde ele está no bucket.
 *
 * @property string $type chave do AttachmentCatalog
 * @property string $name o nome que o cliente deu; não entra na chave do objeto
 * @property string $path a chave do objeto no bucket (`private/attachments/…` ou `public/attachments/…`)
 * @property bool $is_public aberto pela URL do bucket; o privado só sai pela API
 * @property ?string $url a URL gravada do objeto público
 */
class Attachment extends Model
{
    use HasUlids;
    use Scope;

    protected $table = 'file_attachments';

    // Só o AttachmentService cria linha, e por atribuição direta: `path`, `url` e `is_public` não entram por
    // mass assignment de jeito nenhum.
    protected $fillable = ['name'];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'is_public' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** O dono do arquivo: o model que o AttachmentCatalog declara para o uso. */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<string,mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_label' => AttachmentCatalog::label($this->type),
            'name' => $this->name,
            'size' => $this->size,
            'mime_type' => $this->mime_type,
            'is_public' => $this->is_public,
            // Só o público tem URL. O privado sai por GET /file/attachments/{id}/download, com o token.
            'url' => $this->is_public ? $this->url : null,
            'uploaded_by' => $this->relationLoaded('user') ? $this->user?->name : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
