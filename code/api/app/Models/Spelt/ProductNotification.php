<?php

namespace App\Models\Spelt;

use App\Enums\Status\Spelt\ProductNotificationStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Class ProductNotification
 *
 * Um fato do produto que vira aviso ao cliente pelo Spelt (e-mail e sino do portal), com
 * o estado do disparo.
 *
 * Responsabilidades:
 * - Guardar o fato uma vez, com o que o produto viu no momento (`context`)
 * - Guardar o que foi enviado (`data`) e o que o Spelt respondeu
 *
 * Regras de negócio ficam nos Services/Jobs:
 * - App\Services\Spelt\ProductNotifier — grava o fato, enfileira e conduz o disparo
 * - App\Jobs\Spelt\ProductNotificationJob — decide a fila e quando repetir
 *
 * Regras de integridade:
 * - `idempotency_key` é única e derivada do fato, nunca da tentativa: o Spelt a guarda
 *   para sempre, e é ela que faz a nova tentativa devolver o MESMO disparo em vez de
 *   um segundo e-mail ao cliente
 * - O fato fica gravado mesmo quando o aviso não sai (emissão desligada, recusa)
 * - Sai na eliminação de dados da conta (AccountPurgeService). Se o fato for detectado
 *   de novo depois disso, a mesma chave faz o Spelt devolver o disparo antigo, sem reenviar
 *
 * @property int $id
 * @property string $account_id
 * @property string $spelt_tenant_id
 * @property string $event
 * @property string $idempotency_key
 * @property array $data
 * @property array|null $context
 * @property ProductNotificationStatus $status
 * @property int $attempts
 * @property string|null $spelt_notification_id
 * @property string|null $refusal_code
 * @property string|null $last_error
 * @property array|null $channels
 * @property \Carbon\Carbon|null $sent_at
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class ProductNotification extends Model
{
    protected $table = 'spelt_product_notifications';

    protected $fillable = [
        // === Relacionamento ===
        'account_id',             // a conta avisada
        'spelt_tenant_id',        // core_accounts.spelt_tenant_id no momento do fato (o `customer_id` do Spelt)

        // === Fato ===
        'event',                  // valor de ProductNotificationEvent. Sem cast: a linha sobrevive a um `case` removido
        'idempotency_key',        // única; derivada do fato (ProductNotifier::keyFor())
        'data',                   // JSON; o `data` enviado ao Spelt: { "chave declarada no App": escalar }
        'context',                // JSON; o que o produto viu no momento do fato

        // === Disparo ===
        'status',                 // ProductNotificationStatus
        'attempts',               // chamadas feitas ao Spelt
        'spelt_notification_id',  // `data.id` do disparo no Spelt (ULID)
        'refusal_code',           // `code` da recusa (`notification_inactive`…) ou o status HTTP
        'last_error',             // última falha, para diagnóstico
        'channels',               // JSON; [ { "channel": "email|in_app", "status": "queued|sent|failed|partial|skipped|simulated", "reason": ?string } ]
        'sent_at',                // quando o Spelt aceitou
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'context' => 'array',
            'status' => ProductNotificationStatus::class,
            'attempts' => 'integer',
            'channels' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    // === BUSINESS LOGIC - ESTADO (consultas simples) ===

    public function isFinal(): bool
    {
        return $this->status->isFinal();
    }
}
