<?php

namespace App\Services\Spelt;

use App\Enums\Status\Spelt\ProductNotificationStatus;
use App\Enums\Type\Spelt\ProductNotificationEvent;
use App\Jobs\Spelt\ProductNotificationJob;
use App\Models\Core\Account\Account;
use App\Models\Spelt\ProductNotification;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Avisos ao cliente pelas notificações do produto do Spelt.
 *
 * Quem detecta um fato chama `notify()`, que grava o fato e enfileira o disparo. O job
 * chama `deliver()` e, esgotadas as tentativas, `giveUp()`. Contrato:
 * docs/technical/spelt-product-notifications.md. Padrão trazido da iPORTO (2026-12-04).
 *
 *   $notifier->notify(
 *       $account,
 *       ProductNotificationEvent::USAGE_LIMIT_REACHED,
 *       ProductNotifier::keyFor(ProductNotificationEvent::USAGE_LIMIT_REACHED, $account, 'contacts', '2026-12'),
 *       data: ['feature' => 'Contatos', 'limit' => '1.000'],   // só chaves declaradas no App do Spelt
 *       context: ['current' => 1000],                           // o que o produto viu; não sai daqui
 *   );
 *
 * A regra de repetição:
 *  - repete em transporte, timeout, `429` (depois do `Retry-After`), `5xx` e canal
 *    `failed` com `reason: enqueue_failed`, que o Spelt retoma no replay;
 *  - nunca repete os outros `4xx`: a recusa vira `Log::error` com o `code`, e o fato
 *    fica gravado sem o id do disparo;
 *  - sempre com a mesma `Idempotency-Key`, que é a do fato.
 *
 * Falhar o aviso nunca bloqueia o produto: `notify()` não estoura em quem detecta, e
 * quem detecta não espera o Spelt.
 */
class ProductNotifier
{
    /**
     * Linha pendente que nunca teve tentativa, mais velha que isto, perdeu o job (o
     * `dispatch` falhou depois do INSERT). A detecção seguinte do mesmo fato reenfileira.
     * O job normal roda em segundos; um job a mais com a mesma chave não duplica o aviso.
     */
    public const ORPHAN_AFTER_MINUTES = 60;

    /** Tamanho máximo da `Idempotency-Key` no contrato do Spelt. */
    public const KEY_MAX_LENGTH = 255;

    /** O canal que o Spelt não chegou a enfileirar, e que o replay retoma. */
    private const ENQUEUE_FAILED = 'enqueue_failed';

    public function __construct(private readonly SpeltClient $client) {}

    /**
     * A emissão está ligada (`services.spelt.notifications.enabled`).
     *
     * Lida só no job, que roda no worker. Ler também em quem detecta faria web, worker
     * e scheduler decidirem cada um com a sua cópia da env.
     */
    public static function emits(): bool
    {
        return (bool) config('services.spelt.notifications.enabled');
    }

    /**
     * A chave do fato: `{evento}:{spelt_tenant_id}:{o que identifica o fato}`.
     *
     * O que entra em `$fact` é o que torna o fato único: o id do recurso, o ciclo
     * (`2026-12`), a data do cruzamento de um limite. Nunca `uniqid()`, o id do job ou a
     * hora da tentativa: a chave não expira no Spelt, e uma chave por tentativa faz de
     * cada retry um segundo e-mail. Sem `$fact`, o aviso sai uma vez na vida da conta.
     */
    public static function keyFor(ProductNotificationEvent $event, Account $account, string|int ...$fact): string
    {
        return implode(':', [$event->value, $account->spelt_tenant_id, ...$fact]);
    }

    /**
     * Grava o fato e enfileira o aviso. A mesma chave grava uma linha só e enfileira uma
     * vez só, inclusive com duas detecções simultâneas.
     *
     * Devolve null quando o fato não foi gravado: a conta não tem vínculo com o Spelt, ou
     * qualquer falha no caminho (tabela ainda sem migration, banco, fila), que fica no
     * log e nunca chega a quem detectou.
     *
     * @param  string  $idempotencyKey  derivada do fato (keyFor()), nunca de uma tentativa
     * @param  array<string, scalar|null>  $data  o que vai ao Spelt: só chaves declaradas na notificação
     * @param  array<string, mixed>  $context  o que o produto viu no momento do fato; não sai daqui
     */
    public function notify(
        Account $account,
        ProductNotificationEvent $event,
        string $idempotencyKey,
        array $data = [],
        array $context = [],
    ): ?ProductNotification {
        try {
            return $this->record($account, $event, $idempotencyKey, $data, $context);
        } catch (Throwable $e) {
            Log::error('[ProductNotifier] Falha ao gravar ou enfileirar o aviso', [
                'event' => $event->value,
                'account_id' => $account->id,
                'idempotency_key' => $idempotencyKey,
                'error' => Str::limit($e->getMessage(), 500),
            ]);

            return null;
        }
    }

    /**
     * Uma tentativa de disparo.
     *
     * Devolve null quando não há mais o que fazer (aceito, recusado, emissão desligada)
     * e, quando é para repetir, o atraso mínimo em segundos: o `Retry-After` do `429`,
     * ou 0 para o job aplicar o próprio `backoff()`.
     */
    public function deliver(int $notificationId): ?int
    {
        $notification = ProductNotification::find($notificationId);

        if ($notification === null || $notification->isFinal()) {
            return null;
        }

        if (! self::emits()) {
            $notification->update(['status' => ProductNotificationStatus::DISABLED]);

            return null;
        }

        // Repete, não recusa: a env pode faltar no worker durante uma janela de deploy, e
        // recusa é final. Nada reenviaria os fatos detectados nessa janela.
        if (blank(config('services.spelt.url')) || blank(config('services.spelt.api_key'))) {
            $notification->update(['last_error' => 'Integração com o Spelt não configurada (SPELT_API_URL / SPELT_API_KEY).']);

            return 0;
        }

        $notification->increment('attempts');

        $sent = $this->client->sendNotification(
            $notification->event,
            $notification->spelt_tenant_id,
            $notification->data ?? [],
            $notification->idempotency_key,
        );

        if ($sent === null) {
            $error = $this->client->lastError() ?? [];
            $message = $this->describe($error);

            if (! $this->isRetryable($error)) {
                $this->refuse($notification, (string) ($error['code'] ?? $error['status'] ?? 'unknown'), $message);

                return null;
            }

            $notification->update(['last_error' => Str::limit($message, 1000)]);

            return $error['retry_after'] ?? 0;
        }

        $channels = $this->channelsOf($sent);

        // Só o `enqueue_failed` se repete: é o canal que nem entrou na fila do Spelt, e a
        // mesma chave faz o Spelt retomar só ele. `failed` sem esse motivo é entrega que
        // falhou no provedor: o replay devolve o mesmo `failed`, e repetir só gastaria
        // as tentativas para terminar em FAILED um aviso que o Spelt aceitou.
        $unqueued = array_values(array_filter(
            $channels,
            fn (array $channel) => $channel['status'] === 'failed' && $channel['reason'] === self::ENQUEUE_FAILED,
        ));

        $notification->fill([
            'spelt_notification_id' => $sent['id'],
            'channels' => $channels,
        ]);

        if ($unqueued !== []) {
            $notification->last_error = 'Canal não enfileirado no Spelt (enqueue_failed): '
                .implode(', ', array_column($unqueued, 'channel'));
            $notification->save();

            return 0;
        }

        $notification->fill([
            'status' => ProductNotificationStatus::ACCEPTED,
            'sent_at' => now(),
            'last_error' => null,
        ])->save();

        return null;
    }

    /**
     * Tentativas esgotadas: o fato fica, o aviso não saiu.
     *
     * A causa gravada é a da exceção que encerrou o job. Quando o encerramento foi só o
     * teto (`MaxAttemptsExceededException`, ou o job desistindo sem exceção), a causa
     * real é a da última tentativa, que já está em `last_error`.
     */
    public function giveUp(int $notificationId, ?Throwable $exception = null): void
    {
        $notification = ProductNotification::find($notificationId);

        if ($notification === null || $notification->isFinal()) {
            return;
        }

        $byCeiling = $exception === null || $exception instanceof MaxAttemptsExceededException;
        $cause = $byCeiling ? ($notification->last_error ?? $exception?->getMessage()) : $exception->getMessage();

        $notification->update([
            'status' => ProductNotificationStatus::FAILED,
            'last_error' => filled($cause) ? Str::limit($cause, 1000) : null,
        ]);

        Log::error('[ProductNotifier] Aviso não disparado depois de todas as tentativas', [
            'notification_id' => $notification->id,
            'event' => $notification->event,
            'account_id' => $notification->account_id,
            'attempts' => $notification->attempts,
            'last_error' => $notification->last_error,
        ]);
    }

    private function record(
        Account $account,
        ProductNotificationEvent $event,
        string $idempotencyKey,
        array $data,
        array $context,
    ): ?ProductNotification {
        if (blank($account->spelt_tenant_id)) {
            Log::warning('[ProductNotifier] Conta sem vínculo com o Spelt: o fato não foi gravado', [
                'event' => $event->value,
                'account_id' => $account->id,
            ]);

            return null;
        }

        if ($idempotencyKey === '' || strlen($idempotencyKey) > self::KEY_MAX_LENGTH) {
            throw new InvalidArgumentException('Chave de idempotência vazia ou acima de '.self::KEY_MAX_LENGTH.' caracteres.');
        }

        $notification = ProductNotification::createOrFirst(
            ['idempotency_key' => $idempotencyKey],
            [
                'account_id' => $account->id,
                'spelt_tenant_id' => $account->spelt_tenant_id,
                'event' => $event->value,
                'data' => $data,
                'context' => $context === [] ? null : $context,
                'status' => ProductNotificationStatus::PENDING,
                'attempts' => 0,
            ],
        );

        if ($notification->wasRecentlyCreated || $this->lostItsJob($notification)) {
            // `afterCommit`: quem detecta pode estar dentro de uma transação, e o job que
            // rodasse antes do commit não acharia a linha.
            ProductNotificationJob::dispatch($notification->id)->afterCommit();

            if (! $notification->wasRecentlyCreated) {
                // Marca o reenfileiramento, para a detecção seguinte não repetir o job.
                $notification->touch();
            }
        }

        return $notification;
    }

    private function lostItsJob(ProductNotification $notification): bool
    {
        return $notification->status === ProductNotificationStatus::PENDING
            && $notification->attempts === 0
            && $notification->updated_at?->lt(now()->subMinutes(self::ORPHAN_AFTER_MINUTES));
    }

    /**
     * A mesma requisição pode ser repetida mais tarde: transporte ou timeout (sem status),
     * `429`, `5xx` ou 2xx sem corpo válido. Os outros `4xx` são recusa definitiva: repetir
     * devolve a mesma recusa.
     *
     * @param  array{status?: ?int, code?: ?string}  $error  o lastError() do SpeltClient
     */
    private function isRetryable(array $error): bool
    {
        $status = $error['status'] ?? null;

        return $status === null
            || $status === 429
            || $status >= 500
            || ($error['code'] ?? null) === SpeltClient::INVALID_RESPONSE;
    }

    /**
     * A falha em uma linha, para o `last_error`. O `422` diz no `errors` qual campo foi
     * recusado; sem ele a mensagem fica só "Erro de validação." e quem lê não sabe o que corrigir.
     */
    private function describe(array $error): string
    {
        $status = $error['status'] ?? null;
        $body = $error['body'] ?? null;

        if ($status === null) {
            return 'Falha ao comunicar com o Spelt: '.Str::limit((string) (is_string($body) ? $body : ''), 300);
        }

        $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : (string) $body;

        if (is_array($body) && is_array($body['errors'] ?? null)) {
            $message .= ' '.json_encode($body['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return "Spelt respondeu {$status} em POST notification: ".Str::limit((string) $message, 300);
    }

    /**
     * Recusa definitiva. `Log::error` porque cada `code` aqui pede gente: aviso
     * desligado ou apagado no Spelt, chave sem papel, vínculo desatualizado.
     */
    private function refuse(ProductNotification $notification, string $code, string $message): void
    {
        $notification->update([
            'status' => ProductNotificationStatus::REFUSED,
            'refusal_code' => Str::limit($code, 64, ''),
            'last_error' => Str::limit($message, 1000),
        ]);

        Log::error('[ProductNotifier] Aviso recusado pelo Spelt', [
            'notification_id' => $notification->id,
            'event' => $notification->event,
            'account_id' => $notification->account_id,
            'code' => $code,
            'message' => Str::limit($message, 300),
        ]);
    }

    /**
     * O resumo de cada canal, sem as entregas: o endereço do destinatário fica no Spelt.
     *
     * @return list<array{channel: string, status: string, reason: ?string}>
     */
    private function channelsOf(array $sent): array
    {
        return array_values(array_map(fn ($channel) => [
            'channel' => (string) ($channel['channel'] ?? ''),
            'status' => (string) ($channel['status'] ?? ''),
            'reason' => isset($channel['reason']) ? (string) $channel['reason'] : null,
        ], array_filter((array) ($sent['channels'] ?? []), 'is_array')));
    }
}
