<?php

namespace App\Models\Billing;

use App\Models\Core\Account\Account;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Uma devolução de crédito ao cliente, pedida pelo produto e concedida pelo Spelt (`credit-grant` da External API).
 *
 * Regras no `App\Services\Billing\CreditRefundService`: a política por motivo (teto por mês da franquia), a trava por
 * conta e o envio idempotente. O crédito concedido chega ao ledger pelo `credit.granted` de sempre.
 *
 * @property int $id
 * @property string $account_id
 * @property string $reason motivo da política (`config/credits.php` › `refunds`)
 * @property string $reference chave de idempotência, única por conta
 * @property int $quantity
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array|null $meta
 * @property \Carbon\Carbon $requested_at
 * @property \Carbon\Carbon|null $refunded_at nulo = o Spelt ainda não confirmou
 * @property string|null $spelt_credit_id
 * @property int $attempts
 */
class CreditRefund extends Model
{
    protected $table = 'billing_credit_refunds';

    protected $fillable = [
        'account_id', 'reason', 'reference', 'quantity', 'subject_type', 'subject_id', 'meta',
        'requested_at', 'refunded_at', 'spelt_credit_id', 'attempts',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'meta' => 'array',
            'requested_at' => 'datetime',
            'refunded_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** `refunded` ou `pending`: o que a tela mostra. */
    public function state(): string
    {
        return $this->refunded_at ? 'refunded' : 'pending';
    }
}
