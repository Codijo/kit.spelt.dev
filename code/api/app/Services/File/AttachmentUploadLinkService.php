<?php

namespace App\Services\File;

use App\Models\Core\Account\User;
use App\Models\File\Attachment;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Envio de arquivo por endereço de uso único, para quem só manda JSON: um agente pelo servidor MCP do produto.
 *
 * Quem integra pede o endereço para um dono (`create`), já autenticado e com o acesso conferido pelo controller do
 * produto, e manda o arquivo com um `PUT`, sem credencial (`receive`). O arquivo não passa pela conversa do agente.
 *
 * ── Por que o endereço nasce preso ao dono ────────────────────────────────
 *
 * Quem recebe o arquivo já sabe onde ele entra: não há anexo solto esperando uso, nem um segundo passo em que o
 * arquivo de um cliente possa ir parar no registro de outro.
 *
 * ── O token ───────────────────────────────────────────────────────────────
 *
 * Vai na URL, vale `TTL_MINUTES` e uma tentativa, aceita ou recusada. Na cache fica só o sha256 dele. Perder a cache
 * só invalida endereço em aberto: pede-se outro, e por isso não há tabela nem limpeza.
 *
 * ── O que é conferido de novo no envio ────────────────────────────────────
 *
 * O usuário, a assinatura, o papel e o dono podem mudar entre o pedido e o envio: `receive()` lê tudo de novo. O que só
 * o produto conhece (a conexão de API que pediu o endereço) entra por `authorizeUsing()`, com o `$context` do pedido.
 * Tipo, tamanho e limite por dono são os do `AttachmentService::store()`, os mesmos da tela.
 */
class AttachmentUploadLinkService
{
    public const TTL_MINUTES = 10;

    private const CACHE_PREFIX = 'attachment-upload:';

    /** @var (Closure(array<string, mixed>, User): bool)|null */
    private static ?Closure $authorizer = null;

    public function __construct(private readonly AttachmentService $attachments) {}

    /**
     * A conferência do produto na hora do envio: recebe o `$context` do pedido e o usuário; `false` recusa. Registre no
     * `boot()` do AppServiceProvider.
     *
     * @param  (Closure(array<string, mixed>, User): bool)|null  $callback
     */
    public static function authorizeUsing(?Closure $callback): void
    {
        self::$authorizer = $callback;
    }

    /**
     * Cria o endereço para um arquivo deste dono. Recusa já aqui o que o envio recusaria pelo nome ou pela configuração.
     *
     * @param  array<string, mixed>  $context  só valores simples (ids): vai para a cache
     * @return array{token: string, expires_at: Carbon}
     *
     * @throws AttachmentException
     */
    public function create(string $type, Model $owner, User $user, string $name, array $context = []): array
    {
        if (! AttachmentCatalog::has($type)) {
            throw new AttachmentException('Esse tipo de arquivo não existe.');
        }

        if (! AttachmentService::enabled()) {
            throw new AttachmentException(AttachmentService::DISABLED_MESSAGE);
        }

        $extensions = AttachmentCatalog::extensions($type);

        if (! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $extensions, true)) {
            throw new AttachmentException('Esse tipo de arquivo não é aceito aqui. Envie: '.implode(', ', $extensions).'.');
        }

        $token = Str::random(64);
        $expiresAt = now()->addMinutes(self::TTL_MINUTES);

        Cache::put(self::key($token), [
            'type' => $type,
            'owner_id' => (string) $owner->getKey(),
            'account_id' => (string) $user->account_id,
            'user_id' => (string) $user->getKey(),
            'name' => $name,
            'context' => $context,
        ], $expiresAt);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Gasta o token e devolve o pedido, com o usuário. Nulo se o endereço não existe, venceu, já foi usado ou se quem o
     * pediu perdeu o acesso: quem chama responde o mesmo nos quatro casos.
     *
     * @return array{user: User, type: string, owner_id: string, name: string}|null
     */
    public function consume(string $token): ?array
    {
        $key = self::key($token);
        $link = Cache::get($key);

        // `add` é atômico: de dois envios simultâneos no mesmo endereço, só um passa.
        if (! is_array($link) || ! Cache::add($key.':used', true, now()->addMinutes(self::TTL_MINUTES + 1))) {
            return null;
        }

        Cache::forget($key);

        $user = User::query()->whereKey($link['user_id'])->where('account_id', $link['account_id'])->first();

        if (! $user || ! $user->isActive() || ! $user->account?->hasAccess()) {
            return null;
        }

        if (AttachmentCatalog::adminOnly($link['type']) && ! $user->isAdmin()) {
            return null;
        }

        if (self::$authorizer !== null && ! (self::$authorizer)($link['context'], $user)) {
            return null;
        }

        return ['user' => $user, 'type' => $link['type'], 'owner_id' => $link['owner_id'], 'name' => $link['name']];
    }

    /**
     * Guarda o arquivo no dono do pedido. Nulo se o dono deixou de existir.
     *
     * @param  array{user: User, type: string, owner_id: string, name: string}  $link  de `consume()`
     * @param  resource  $body
     *
     * @throws AttachmentException
     * @throws \Illuminate\Validation\ValidationException
     */
    public function receive(array $link, $body): ?Attachment
    {
        $owner = $this->attachments->resolveOwner($link['type'], $link['owner_id'], (string) $link['user']->account_id);

        if ($owner === null) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'attachment-');

        try {
            // Um byte além do teto basta para a validação recusar: o resto do corpo não é lido.
            $file = fopen($path, 'wb');
            $size = stream_copy_to_stream($body, $file, AttachmentCatalog::maxKilobytes($link['type']) * 1024 + 1);
            fclose($file);

            if (! $size) {
                throw new AttachmentException('O arquivo veio vazio. Peça outro endereço e envie de novo.');
            }

            return $this->attachments->store($link['type'], $owner, new UploadedFile($path, $link['name'], null, null, true), $link['user']);
        } finally {
            @unlink($path);
        }
    }

    private static function key(string $token): string
    {
        return self::CACHE_PREFIX.hash('sha256', $token);
    }
}
