<?php

namespace App\Jobs\Spelt;

use App\Services\Spelt\ProductNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Leva um aviso gravado ao Spelt. A regra está no `ProductNotifier`; o job só decide
 * a fila e quando repetir.
 *
 * ⚠️ O teto de tentativas não é enfeite. O Spelt retoma no replay o canal gravado como
 *    `enqueue_failed`; se a resposta continuar trazendo esse estado, cada uma pediria
 *    nova tentativa para sempre. Esgotadas as tentativas, `failed()` grava a falha.
 *
 * O `timeout` cobre uma chamada com folga: o `SpeltClient` espera até 10 s e não repete
 * por dentro. Quem repete é a fila, sempre com a mesma `Idempotency-Key`.
 */
class ProductNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public int $timeout = 30;

    /** Nenhum `Retry-After` segura o aviso por mais de um dia. */
    public const MAX_DELAY = 86400;

    public function __construct(public readonly int $notificationId)
    {
        // Fila/connection no construtor (ver CLAUDE.md, "Jobs"). A fila precisa estar em
        // config/horizon.php; sem a env, cai na 'default'.
        $this->onConnection('redis');
        $this->onQueue(env('QUEUE_SPELT_NOTIFICATION', 'default'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600];
    }

    public function handle(ProductNotifier $notifier): void
    {
        $minimumDelay = $notifier->deliver($this->notificationId);

        if ($minimumDelay === null) {
            return;
        }

        // Na última tentativa, voltar à fila só adiaria o `failed()`: a retirada seguinte
        // não chama o Spelt, só acusa o teto. Sem exceção, `giveUp()` grava a causa da
        // tentativa, que já está em `last_error`.
        if ($this->attempts() >= $this->tries) {
            $this->fail();

            return;
        }

        $delays = $this->backoff();
        $step = $delays[min($this->attempts() - 1, count($delays) - 1)];

        $this->release(min(max($minimumDelay, $step), self::MAX_DELAY));
    }

    public function failed(?Throwable $exception): void
    {
        app(ProductNotifier::class)->giveUp($this->notificationId, $exception);
    }
}
