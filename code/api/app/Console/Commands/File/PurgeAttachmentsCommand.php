<?php

namespace App\Console\Commands\File;

use App\Models\File\Attachment;
use App\Services\File\AttachmentCatalog;
use App\Services\File\AttachmentService;
use Illuminate\Console\Command;

/**
 * Limpa o que sobrou dos anexos: linha sem dono e objeto sem linha.
 *
 * ── Por que isto existe ───────────────────────────────────────────────────
 *
 * O envio grava o objeto antes da linha e a exclusão apaga a linha antes do objeto: toda falha no meio deixa um
 * objeto no bucket que nenhuma consulta encontra. E o dono apagado sem passar pelo `AttachmentService::deleteFor()`
 * deixa linha e objeto de um registro que não existe mais. Os dois são arquivo de cliente guardado sem ninguém saber.
 *
 * ── O que ele NÃO apaga ───────────────────────────────────────────────────
 *
 *  - objeto com menos de uma hora: pode ser um envio em andamento, com a linha ainda por gravar;
 *  - objeto fora da raiz `attachments/`: o que o produto grava no bucket por conta própria não é deste módulo;
 *  - linha de um uso que saiu do catálogo: tirar uma entrada por engano não pode apagar os arquivos dela. Só avisa.
 */
class PurgeAttachmentsCommand extends Command
{
    protected $signature = 'attachment:purge
        {--dry-run : Só mostra o que seria apagado}';

    protected $description = 'Apaga anexos cujo dono não existe mais (linha + objeto) e objetos órfãos no bucket.';

    public function handle(AttachmentService $attachments): int
    {
        if (! AttachmentService::enabled()) {
            $this->info('Storage não configurado (STORAGE_*): nada a limpar.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $mark = $dryRun ? '  · ' : '  - ';

        $ownerless = $attachments->ownerless();

        foreach ($ownerless as $attachment) {
            $this->line("{$mark}{$attachment->id} · ".AttachmentCatalog::label($attachment->type)." · {$attachment->name} (dono não existe mais)");

            if (! $dryRun) {
                $attachments->delete($attachment);
            }
        }

        // Depois das linhas: o objeto de uma linha recém-apagada não pode reaparecer aqui como órfão a apagar duas vezes.
        $orphans = $attachments->orphans();

        foreach ($orphans as $path) {
            $this->line("{$mark}{$path} (órfão)");

            if (! $dryRun) {
                $attachments->forget($path);
            }
        }

        $unknown = Attachment::whereNotIn('type', array_keys(AttachmentCatalog::all()))->count();

        if ($unknown > 0) {
            $this->warn("{$unknown} anexo(s) de uso que não está mais no AttachmentCatalog. Nada foi apagado: devolva a entrada ou apague as linhas por decisão.");
        }

        $this->newLine();
        $this->info(sprintf(
            '%s %d anexo(s) sem dono e %d objeto(s) órfão(s).',
            $dryRun ? 'Seriam apagados:' : 'Apagados:',
            $ownerless->count(),
            count($orphans),
        ));

        return self::SUCCESS;
    }
}
