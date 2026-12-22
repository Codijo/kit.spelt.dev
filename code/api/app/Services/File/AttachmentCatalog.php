<?php

namespace App\Services\File;

use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use LogicException;

/**
 * Onde este produto aceita arquivo.
 *
 * Nasce vazio: o kit traz a máquina, o produto traz os usos.
 *
 * ── Como acrescentar um uso ───────────────────────────────────────────────
 *
 * Uma entrada em `all()`:
 *
 *        'deal' => [
 *            'label' => 'Arquivos do negócio',
 *            'model' => Deal::class,          // o dono; a tabela dele tem `account_id`
 *            'public' => false,
 *            'max_files' => 10,
 *            'max_kilobytes' => 10240,
 *            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'docx', 'xlsx'],
 *        ],
 *
 * Não há passo 2: envio, limite, download conferindo a conta, exclusão, limpeza de órfãos e eliminação da conta já
 * funcionam. Na tela, o cartão é `<x-shared.attachments type="deal" owner="deal.id" />`.
 *
 * Chaves opcionais:
 *  - `replace`     no limite, o envio novo tira o mais antigo (avatar, logo: `max_files` 1 + `replace` true);
 *  - `admin_only`  só quem administra a conta envia e exclui (`User::isAdmin()`).
 *
 * ── Por que é uma allowlist ───────────────────────────────────────────────
 *
 * O uso vem da tela e decide em qual tabela o dono é procurado, que extensões entram e se o arquivo fica aberto na
 * internet. Aceitar qualquer string é deixar o cliente escolher as três coisas.
 *
 * ── Por que o público só aceita imagem ────────────────────────────────────
 *
 * Arquivo público é servido pelo bucket a quem tiver a URL, sem sessão e para sempre. PDF e planilha de cliente não
 * podem morar ali, e HTML ou SVG servidos pelo bucket viram página com script. O uso público fica restrito a imagem
 * rasterizada de `PUBLIC_EXTENSIONS`; declarar outra extensão num uso público é erro de quem escreveu o catálogo.
 */
class AttachmentCatalog
{
    /** O que um uso público pode aceitar. SVG fica fora: o kit não tem sanitizador. */
    public const PUBLIC_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    private const DEFAULT_MAX_FILES = 10;

    private const DEFAULT_MAX_KILOBYTES = 10240;

    /**
     * Substitui o catálogo durante um teste, como o `ExportCatalog::fake()`. Fora de teste, ninguém chama.
     *
     * @var array<string,array<string,mixed>>|null
     */
    private static ?array $fake = null;

    public static function fake(array $types): void
    {
        self::$fake = $types;
    }

    public static function restore(): void
    {
        self::$fake = null;
    }

    /**
     * `model`          classe do dono do arquivo (tabela com `account_id`, ou a própria Account)
     * `public`         true = imagem aberta pela URL do bucket; false = só pela API
     * `max_files`      arquivos por dono
     * `max_kilobytes`  tamanho de cada arquivo
     * `extensions`     o que entra, em minúsculas
     *
     * @return array<string, array<string,mixed>>
     */
    public static function all(): array
    {
        return self::$fake ?? [
            // Os usos do seu produto entram aqui. Ver o exemplo no topo desta classe.

            ...self::examples(),
        ];
    }

    /**
     * EXEMPLO — o produto apaga este método (e a linha acima) quando declarar o primeiro uso de verdade.
     *
     * Três usos sobre os models que o kit tem, só em `local`: sustentam a tela de exemplo da Platform
     * (`/dev/attachments`), que existe para o cartão ser visto antes de haver tela de produto. Fora de `local`
     * devolve vazio: em produção e na suíte o catálogo do kit continua sem uso nenhum.
     *
     * @return array<string, array<string,mixed>>
     */
    private static function examples(): array
    {
        if (! app()->isLocal()) {
            return [];
        }

        return [
            // Privado, vários por dono: o caso do PDF num Negócio.
            'example_document' => [
                'label' => 'Documentos (exemplo)', 'model' => User::class, 'public' => false,
                'max_files' => 3, 'max_kilobytes' => 5120, 'extensions' => ['pdf', 'png', 'jpg', 'jpeg'],
            ],
            // Público, um por dono, o novo tira o antigo: avatar, logo.
            'example_avatar' => [
                'label' => 'Foto (exemplo)', 'model' => User::class, 'public' => true,
                'max_files' => 1, 'replace' => true, 'max_kilobytes' => 2048, 'extensions' => ['png', 'jpg', 'jpeg', 'webp'],
            ],
            // Da conta, só de quem a administra.
            'example_contract' => [
                'label' => 'Contrato (exemplo)', 'model' => Account::class, 'public' => false, 'admin_only' => true,
                'max_files' => 1, 'max_kilobytes' => 5120, 'extensions' => ['pdf'],
            ],
        ];
    }

    public static function get(string $type): ?array
    {
        $meta = self::all()[$type] ?? null;

        if ($meta !== null && ($meta['public'] ?? false) && array_diff($meta['extensions'] ?? [], self::PUBLIC_EXTENSIONS)) {
            throw new LogicException("AttachmentCatalog: o uso público [{$type}] só aceita imagem (".implode(', ', self::PUBLIC_EXTENSIONS).').');
        }

        return $meta;
    }

    public static function has(string $type): bool
    {
        return self::get($type) !== null;
    }

    public static function label(string $type): string
    {
        return self::all()[$type]['label'] ?? $type;
    }

    /** @return class-string<\Illuminate\Database\Eloquent\Model>|null */
    public static function modelFor(string $type): ?string
    {
        return self::get($type)['model'] ?? null;
    }

    public static function isPublic(string $type): bool
    {
        return (bool) (self::get($type)['public'] ?? false);
    }

    public static function replaces(string $type): bool
    {
        return (bool) (self::get($type)['replace'] ?? false);
    }

    public static function adminOnly(string $type): bool
    {
        return (bool) (self::get($type)['admin_only'] ?? false);
    }

    public static function maxFiles(string $type): int
    {
        return max(1, (int) (self::get($type)['max_files'] ?? self::DEFAULT_MAX_FILES));
    }

    public static function maxKilobytes(string $type): int
    {
        return (int) (self::get($type)['max_kilobytes'] ?? self::DEFAULT_MAX_KILOBYTES);
    }

    /** @return array<int, string> */
    public static function extensions(string $type): array
    {
        return array_values(array_map('strtolower', self::get($type)['extensions'] ?? []));
    }

    /**
     * Os limites de um uso, no formato que a tela consome.
     *
     * @return array<string,mixed>
     */
    public static function forUi(string $type): array
    {
        return [
            'value' => $type,
            'label' => self::label($type),
            'public' => self::isPublic($type),
            'replace' => self::replaces($type),
            'admin_only' => self::adminOnly($type),
            'max_files' => self::maxFiles($type),
            'max_kilobytes' => self::maxKilobytes($type),
            'extensions' => self::extensions($type),
        ];
    }
}
