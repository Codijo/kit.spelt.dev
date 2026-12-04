<?php

namespace App\Enums\Status\Spelt;

/**
 * Estado do disparo de um aviso no Spelt.
 *
 * `ACCEPTED` quer dizer que o Spelt aceitou o disparo, não que o e-mail chegou: canal
 * pulado (`unsubscribed`, `no_email`, `preference_disabled`) vem com `201` do mesmo
 * jeito e não é erro. O que cada canal fez fica em `channels`.
 */
enum ProductNotificationStatus: string
{
    /** Fato gravado; disparo em andamento ou aguardando nova tentativa. */
    case PENDING = 'pending';

    /** O Spelt aceitou o disparo e nenhum canal pede nova tentativa. */
    case ACCEPTED = 'accepted';

    /** Recusa definitiva do Spelt (`refusal_code`). Não se repete. */
    case REFUSED = 'refused';

    /** Esgotou as tentativas sem o Spelt aceitar. */
    case FAILED = 'failed';

    /** A emissão estava desligada quando o job rodou. O fato fica, o aviso não sai. */
    case DISABLED = 'disabled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendente',
            self::ACCEPTED => 'Aceito pelo Spelt',
            self::REFUSED => 'Recusado pelo Spelt',
            self::FAILED => 'Falhou após as tentativas',
            self::DISABLED => 'Emissão desligada',
        };
    }

    /** Nada mais acontece com o disparo: o job que o encontrar assim termina sem chamar o Spelt. */
    public function isFinal(): bool
    {
        return $this !== self::PENDING;
    }
}
