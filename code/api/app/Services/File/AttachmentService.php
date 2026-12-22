<?php

namespace App\Services\File;

use App\Contracts\Storage\BucketInterface;
use App\Events\File\AttachmentDeleted;
use App\Events\File\AttachmentStored;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use App\Models\File\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Os arquivos que o cliente envia: guardar, entregar, excluir e limpar.
 *
 * ── A ordem das duas gravações ────────────────────────────────────────────
 *
 * O objeto vai para o bucket ANTES da linha, e sai DEPOIS dela. Uma falha no meio deixa no máximo um objeto sem
 * linha, que o `attachment:purge` recolhe. A ordem contrária mostraria na tela um arquivo que não abre.
 *
 * ── A chave do objeto ─────────────────────────────────────────────────────
 *
 *     {private|public}/attachments/{conta}/{uso}/{dono}/{id}.{ext}
 *
 * Leva o id da linha, nunca o nome do arquivo: nome de cliente tem acento, espaço, barra e dado pessoal. O prefixo
 * vem primeiro porque é por ele que o bucket libera leitura pública (`public/*`), e a conta vem logo depois da raiz
 * para a eliminação da conta apagar tudo dela com dois prefixos.
 *
 * A raiz `attachments/` é do módulo. O produto que gravar outra coisa no bucket pelo `BucketInterface` usa outra raiz
 * (`private/media/…`): a limpeza de órfãos apaga, dentro desta, todo objeto que não tem linha.
 *
 * ── O que o produto faz a mais ────────────────────────────────────────────
 *
 * Guardar emite `AttachmentStored` e excluir emite `AttachmentDeleted`, dentro da transação. O produto que registra o
 * arquivo num histórico ouve os dois, e a regra vale para o cartão da tela e para qualquer outra rota.
 */
class AttachmentService
{
    public const ROOT = 'attachments/';

    public const DISABLED_MESSAGE = 'O envio de arquivos ainda não está disponível.';

    /** O objeto recém-gravado pode ser um envio em andamento: a linha dele ainda não existe. */
    private const ORPHAN_GRACE_MINUTES = 60;

    public function __construct(private readonly BucketInterface $storage) {}

    /**
     * Há onde guardar? Sem bucket configurado o produto sobe normalmente, o envio é recusado com mensagem e a tela
     * mostra a ação desabilitada com o motivo.
     */
    public static function enabled(): bool
    {
        return filled(config('storage.bucket')) && filled(config('storage.key')) && filled(config('storage.secret'));
    }

    /**
     * O dono do arquivo, DENTRO da conta: o id vem da tela, e sem a conta na consulta ele apontaria para o registro
     * de outro cliente.
     */
    public function resolveOwner(string $type, string $id, string $accountId): ?Model
    {
        $class = AttachmentCatalog::modelFor($type);

        if ($class === null) {
            return null;
        }

        $model = new $class;

        if ($model instanceof Account) {
            return $id === $accountId ? $model->newQuery()->find($id) : null;
        }

        return $model->newQuery()
            ->whereKey($id)
            ->where($model->qualifyColumn('account_id'), $accountId)
            ->first();
    }

    /** @return Collection<int, Attachment> */
    public function listFor(string $type, Model $owner): Collection
    {
        return $this->queryFor($type, $owner)->with('user')->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Guarda o arquivo do dono.
     *
     * @throws AttachmentException recusa de negócio, com a mensagem para a tela
     * @throws \Illuminate\Validation\ValidationException arquivo fora do que o uso aceita (422, em `errors.file`)
     */
    public function store(string $type, Model $owner, UploadedFile $upload, ?User $actor = null): Attachment
    {
        if (! AttachmentCatalog::has($type)) {
            throw new AttachmentException('Esse tipo de arquivo não existe.');
        }

        if (! self::enabled()) {
            throw new AttachmentException(self::DISABLED_MESSAGE);
        }

        $this->validateUpload($type, $upload);

        $max = AttachmentCatalog::maxFiles($type);
        $replaces = AttachmentCatalog::replaces($type);
        $public = AttachmentCatalog::isPublic($type);

        // Recusa barata, antes de mandar o arquivo ao bucket. A que vale é a de dentro da trava.
        if (! $replaces && $this->queryFor($type, $owner)->count() >= $max) {
            throw new AttachmentException($this->limitMessage($max));
        }

        $body = (string) file_get_contents($upload->getRealPath());

        $attachment = new Attachment;
        $attachment->id = $attachment->newUniqueId();
        $attachment->account_id = $owner instanceof Account ? $owner->getKey() : $owner->getAttribute('account_id');
        $attachment->user_id = $actor?->getKey();
        $attachment->type = $type;
        $attachment->attachable_type = $owner->getMorphClass();
        $attachment->attachable_id = (string) $owner->getKey();
        $attachment->name = Str::limit(basename($upload->getClientOriginalName()), 250, '');
        $attachment->mime_type = $upload->getMimeType();
        $attachment->size = strlen($body);
        $attachment->checksum = hash('sha256', $body);
        $attachment->is_public = $public;
        $attachment->path = self::key($attachment, strtolower($upload->getClientOriginalExtension()));

        $result = $this->storage->putObject($this->bucket(), $attachment->path, $body, $public ? 'public-read' : 'private');

        if (! is_array($result)) {
            // A resposta do provedor é para quem opera, não para o cliente.
            report(new RuntimeException("Storage recusou o envio do anexo [{$type}]: {$result}"));

            throw new AttachmentException('Não foi possível guardar o arquivo agora. Tente de novo em instantes.');
        }

        $attachment->url = $public ? ($result['ObjectURL'] ?? null) : null;

        try {
            $replaced = DB::transaction(function () use ($type, $owner, $attachment, $max, $replaces, $actor) {
                // A trava no dono faz dois envios simultâneos respeitarem o limite.
                $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->first();

                $existing = $this->queryFor($type, $owner)->orderBy('created_at')->orderBy('id')->get();
                $overflow = $existing->count() - $max + 1;
                $replaced = new Collection;

                if ($overflow > 0) {
                    if (! $replaces) {
                        throw new AttachmentException($this->limitMessage($max));
                    }

                    $replaced = $existing->take($overflow);
                    Attachment::whereKey($replaced->modelKeys())->delete();
                    $replaced->each(fn (Attachment $old) => event(new AttachmentDeleted($old, $actor)));
                }

                $attachment->save();
                event(new AttachmentStored($attachment, $actor));

                return $replaced;
            });
        } catch (Throwable $e) {
            $this->forget($attachment->path);

            throw $e;
        }

        // O que deu lugar ao novo sai do bucket depois do commit: objeto apagado não volta com o rollback.
        $replaced->each(fn (Attachment $old) => $this->forget($old->path));

        return $attachment;
    }

    /** O conteúdo do arquivo, lido do bucket aos poucos. Lança se o objeto não estiver mais lá. */
    public function stream(Attachment $attachment): StreamInterface
    {
        return $this->storage->getObjectStream($this->bucket(), $attachment->path, true);
    }

    public function delete(Attachment $attachment, ?User $actor = null): void
    {
        DB::transaction(function () use ($attachment, $actor) {
            $attachment->delete();
            event(new AttachmentDeleted($attachment, $actor));
        });

        $this->forget($attachment->path);
    }

    /**
     * Todos os arquivos de um dono, de qualquer uso. Chame ao apagar o dono; o que escapar, o `attachment:purge`
     * recolhe no dia seguinte.
     */
    public function deleteFor(Model $owner): int
    {
        $attachments = Attachment::query()
            ->where('attachable_type', $owner->getMorphClass())
            ->where('attachable_id', (string) $owner->getKey())
            ->get();

        $attachments->each(fn (Attachment $attachment) => $this->delete($attachment));

        return $attachments->count();
    }

    /** Tudo da conta no bucket, na eliminação dela. As linhas saem no AccountPurgeService. */
    public function deleteAccountFiles(string $accountId): void
    {
        if (! self::enabled()) {
            return;
        }

        foreach ([BucketInterface::PRIVATE_PREFIX, BucketInterface::PUBLIC_PREFIX] as $prefix) {
            rescue(fn () => $this->storage->deleteObjectsByPrefix($this->bucket(), $prefix.self::ROOT.$accountId.'/'));
        }
    }

    /**
     * Linhas cujo dono não existe mais: o dono foi apagado sem passar pelo `deleteFor()`.
     *
     * Dono com soft delete continua existindo na tabela, e os arquivos dele ficam.
     *
     * @return Collection<int, Attachment>
     */
    public function ownerless(): Collection
    {
        $rows = new Collection;

        foreach (array_keys(AttachmentCatalog::all()) as $type) {
            $class = AttachmentCatalog::modelFor($type);
            $model = new $class;
            $table = $model->getTable();
            $key = $model->getKeyName();

            $rows = $rows->concat(
                Attachment::query()
                    ->where('type', $type)
                    ->where('attachable_type', $model->getMorphClass())
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from($table)
                        ->whereColumn("{$table}.{$key}", 'file_attachments.attachable_id'))
                    ->get()
            );
        }

        return $rows;
    }

    /**
     * Objetos da raiz do módulo sem linha, com mais de uma hora.
     *
     * @return array<int, string>
     */
    public function orphans(): array
    {
        $cutoff = now()->subMinutes(self::ORPHAN_GRACE_MINUTES)->getTimestamp();
        $orphans = [];
        $batch = [];

        $flush = function () use (&$batch, &$orphans) {
            if ($batch !== []) {
                $known = Attachment::whereIn('path', $batch)->pluck('path')->all();
                array_push($orphans, ...array_values(array_diff($batch, $known)));
                $batch = [];
            }
        };

        foreach ([BucketInterface::PRIVATE_PREFIX, BucketInterface::PUBLIC_PREFIX] as $prefix) {
            foreach ($this->storage->listObjects($this->bucket(), $prefix.self::ROOT) as $object) {
                // Sem data não dá para saber se é um envio em andamento: fica.
                if ($object['LastModified'] === null || $object['LastModified']->getTimestamp() > $cutoff) {
                    continue;
                }

                $batch[] = $object['Key'];

                if (count($batch) >= 500) {
                    $flush();
                }
            }
        }

        $flush();

        return $orphans;
    }

    /** Apaga o objeto, sem lançar: o que falhar aqui vira órfão e sai na limpeza. */
    public function forget(string $path): void
    {
        if (self::enabled()) {
            rescue(fn () => $this->storage->deleteObject($this->bucket(), $path));
        }
    }

    private static function key(Attachment $attachment, string $extension): string
    {
        $prefix = $attachment->is_public ? BucketInterface::PUBLIC_PREFIX : BucketInterface::PRIVATE_PREFIX;

        return $prefix.self::ROOT."{$attachment->account_id}/{$attachment->type}/{$attachment->attachable_id}/{$attachment->id}.{$extension}";
    }

    private function queryFor(string $type, Model $owner)
    {
        return Attachment::query()
            ->where('type', $type)
            ->where('attachable_type', $owner->getMorphClass())
            ->where('attachable_id', (string) $owner->getKey());
    }

    /**
     * Extensão e conteúdo dentro do que o uso aceita. `extensions` olha o nome; `mimes` olha o conteúdo: um
     * executável renomeado para `.pdf` passa na primeira e cai na segunda.
     */
    private function validateUpload(string $type, UploadedFile $upload): void
    {
        $extensions = implode(',', AttachmentCatalog::extensions($type));
        $megabytes = rtrim(rtrim(number_format(AttachmentCatalog::maxKilobytes($type) / 1024, 1, ',', ''), '0'), ',');
        $notAccepted = 'Esse tipo de arquivo não é aceito aqui. Envie: '.str_replace(',', ', ', $extensions).'.';

        Validator::make(['file' => $upload], [
            'file' => ['file', "extensions:{$extensions}", "mimes:{$extensions}", 'max:'.AttachmentCatalog::maxKilobytes($type)],
        ], [
            'file.extensions' => $notAccepted,
            'file.mimes' => $notAccepted,
            'file.max' => "O arquivo passa do limite de {$megabytes} MB.",
        ])->validate();
    }

    private function limitMessage(int $max): string
    {
        return $max === 1
            ? 'Já existe um arquivo aqui. Exclua-o antes de enviar outro.'
            : "O limite aqui é de {$max} arquivos. Exclua um antes de enviar outro.";
    }

    private function bucket(): string
    {
        return (string) config('storage.bucket');
    }
}
