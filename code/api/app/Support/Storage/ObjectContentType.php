<?php

namespace App\Support\Storage;

/**
 * O `Content-Type` com que um objeto vai para o bucket, lido do CONTEÚDO. Veio do Spelt.
 *
 * Sem tipo, o bucket entrega tudo como `application/octet-stream`. PNG e JPG aparecem mesmo assim porque o navegador
 * adivinha imagem rasterizada pelos bytes; o PDF aberto pela URL vira download em vez de abrir.
 *
 * 🔴 Só tipos de mídia de uma lista fechada recebem tipo. Texto, HTML e o resto seguem `application/octet-stream`: um
 * objeto público servido como `text/html` pelo bucket viraria página com script. O SVG fica FORA de propósito: servido
 * como `image/svg+xml` ele é documento ativo para quem abre a URL, e o kit não tem o sanitizador que o Spelt usa
 * antes de gravar (`SvgSanitizer`). Para aceitar SVG, traga o sanitizador junto com a entrada desta lista.
 */
class ObjectContentType
{
    /** Tipo lido pelo `finfo` → tipo gravado no objeto. */
    private const TYPES = [
        'image/jpeg' => 'image/jpeg',
        'image/png' => 'image/png',
        'image/gif' => 'image/gif',
        'image/webp' => 'image/webp',
        'image/avif' => 'image/avif',
        'application/pdf' => 'application/pdf',
        'audio/mpeg' => 'audio/mpeg',
        'audio/ogg' => 'audio/ogg',
        'audio/wav' => 'audio/wav',
        'audio/x-wav' => 'audio/wav',
        'audio/mp4' => 'audio/mp4',
        'audio/webm' => 'audio/webm',
        'video/mp4' => 'video/mp4',
        'video/webm' => 'video/webm',
        'video/quicktime' => 'video/quicktime',
    ];

    /** Tipo do conteúdo, ou null para deixar o padrão do bucket (`application/octet-stream`). */
    public static function detect(mixed $body): ?string
    {
        if (! is_string($body) || $body === '') {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '';

        return self::TYPES[$mime] ?? null;
    }
}
