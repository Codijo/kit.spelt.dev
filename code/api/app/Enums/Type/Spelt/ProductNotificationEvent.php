<?php

namespace App\Enums\Type\Spelt;

/**
 * Notificações do produto que o Seller dispara pelo Spelt.
 *
 * ── Ponto de extensão do produto ─────────────────────────────────────
 *
 * Um `case` por aviso. O valor é a CHAVE da notificação criada no App do Spelt
 * (Comunicação → Notificações do produto): renomear aqui sem renomear lá faz todo
 * disparo voltar `404 notification_not_found`. Os dados de cada aviso (`data`) também
 * são declarados lá, e o Spelt ignora chave que não foi declarada.
 *
 * O `USAGE_LIMIT_REACHED` é só o exemplo: troque pelos avisos do produto. Contrato e
 * passo a passo: docs/technical/spelt-product-notifications.md.
 */
enum ProductNotificationEvent: string
{
    /** Exemplo: a conta chegou ao limite de uma feature do plano. */
    case USAGE_LIMIT_REACHED = 'usage.limit_reached';

    public function label(): string
    {
        return match ($this) {
            self::USAGE_LIMIT_REACHED => 'Limite do plano atingido',
        };
    }
}
