<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos ao cliente disparados pelo Spelt (notificações do produto).
 *
 * Uma linha por FATO, com o estado do disparo junto. A unicidade é a da
 * `Idempotency-Key`: ela é derivada do fato (`usage.limit_reached:{tenant}:{feature}:{ciclo}`),
 * e o Spelt a guarda para sempre. Duas detecções do mesmo fato dão uma linha e um disparo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spelt_product_notifications', function (Blueprint $table) {
            $table->id();

            // Sem FK, como `ai_usage_logs`: a linha sai na eliminação da conta (AccountPurgeService).
            $table->ulid('account_id')->index();
            $table->string('spelt_tenant_id', 26);   // o `customer_id` do Spelt no momento do fato

            // `ProductNotificationEvent`: a chave da notificação no App do Spelt.
            $table->string('event', 100);

            // Até 255 no contrato do Spelt.
            $table->string('idempotency_key', 255)->unique();

            $table->json('data');                // o `data` enviado ao Spelt
            $table->json('context')->nullable(); // o que o produto viu no momento do fato; não sai daqui

            $table->string('status', 20)->default('pending'); // ProductNotificationStatus
            $table->unsignedSmallInteger('attempts')->default(0);

            $table->string('spelt_notification_id', 26)->nullable(); // `data.id` do disparo no Spelt
            $table->string('refusal_code', 64)->nullable();          // `code` da recusa, ou o status HTTP
            $table->text('last_error')->nullable();
            $table->json('channels')->nullable(); // [ { "channel": "email", "status": "queued", "reason": null } ]

            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            // Contagem por período: por evento e data do fato.
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spelt_product_notifications');
    }
};
