<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devoluções de crédito ao cliente (`CreditRefundService`, 2026-12-14). Uma linha por devolução pedida: reservada no
 * pedido (`requested_at`, é ela que conta o teto do motivo no ciclo) e confirmada quando o Spelt concede o lote
 * (`refunded_at`). Sem confirmação, o `spelt:credit:flush` tenta de novo com a mesma `reference`.
 *
 * O motivo e o assunto são do produto (`config/credits.php` › `refunds`). Histórico de cobrança: fica na eliminação
 * da conta, como o ledger (`AccountPurgeService::KEPT_TABLES`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_credit_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('account_id')->constrained('core_accounts')->cascadeOnDelete();
            $table->string('reason', 64);                       // motivo da política (config/credits.php › refunds)
            $table->string('reference');                        // idempotência: único por conta, vai ao Spelt
            $table->unsignedInteger('quantity');
            // O que motivou, sem FK. Id em texto: serve a ULID, UUID ou inteiro.
            $table->string('subject_type')->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('refunded_at')->nullable();       // o Spelt concedeu; nulo = pendente
            $table->string('spelt_credit_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();

            $table->unique(['account_id', 'reference']);
            $table->index(['account_id', 'reason', 'requested_at']);
            $table->index(['refunded_at', 'requested_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_credit_refunds');
    }
};
