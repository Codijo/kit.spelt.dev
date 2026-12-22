<?php

namespace App\Contracts\Storage;

/**
 * O storage de objetos do produto. Veio do Spelt (`api.spelt.com.br`), com `listObjects()` e os prefixos a mais.
 *
 * Implementação única: `App\Services\Storage\S3CompatibleBucket`, para qualquer provedor que fale S3. Injete este
 * contrato no construtor; nos testes, troque-o por `Tests\Support\Storage\InMemoryBucket`.
 */
interface BucketInterface
{
    /**
     * Todo objeto público mora sob este prefixo. É o que permite liberar leitura por policy só do que é público
     * (AWS com ACL desligada, MinIO), e o que o `storage:check --create` libera em DEV.
     */
    public const PUBLIC_PREFIX = 'public/';

    /** O resto: só sai por URL pré-assinada ou pela API, que confere a conta. */
    public const PRIVATE_PREFIX = 'private/';

    /**
     * Faz upload de um objeto para o bucket/space.
     *
     * Retorna o array do resultado com 'ObjectURL' garantido,
     * ou a mensagem de erro como string em caso de falha.
     *
     * Sem `$contentType`, o tipo é lido do conteúdo (`ObjectContentType::detect()`); fora da lista de mídia, fica o
     * padrão do bucket.
     */
    public function putObject(string $bucket, string $key, string $body, string $acl = 'public-read', ?string $contentType = null): array|string;

    /**
     * Faz upload de um recurso (stream/resource PHP) sem carregar em memória.
     * Indicado para arquivos gerados pelo ffmpeg ou outros arquivos grandes em disco.
     *
     * @param  resource  $resource
     */
    public function putObjectStream(string $bucket, string $key, mixed $resource, string $acl = 'public-read'): array|string;

    /**
     * Retorna o conteúdo de um objeto como string.
     * Para arquivos grandes, prefira downloadObject().
     */
    public function getObject(string $bucket, string $key): string;

    /**
     * Faz stream de um objeto diretamente para um arquivo local.
     * Indicado para arquivos grandes para evitar carregar tudo em memória.
     */
    public function downloadObject(string $bucket, string $key, string $savePath): bool;

    // =========================================================================
    // MULTIPART UPLOAD
    // =========================================================================

    /**
     * Inicia uma sessão de upload multipart no storage.
     * Retorna o UploadId que deve ser passado nas chamadas subsequentes.
     */
    public function createMultipartUpload(string $bucket, string $key, string $acl = 'public-read'): string;

    /**
     * Gera uma URL pré-assinada para o upload de uma parte específica.
     * A URL aceita PUT direto do browser sem autenticação adicional.
     *
     * @param  string  $expiry  Formato aceito pelo SDK (ex: '+24 hours', '+1 hour')
     */
    public function presignUploadPart(string $bucket, string $key, string $uploadId, int $partNumber, string $expiry = '+24 hours'): string;

    /**
     * Finaliza o upload multipart, montando as partes no storage.
     * Retorna o array do resultado com 'ObjectURL' garantido.
     *
     * @param  array<int, array{PartNumber: int, ETag: string}>  $parts
     */
    public function completeMultipartUpload(string $bucket, string $key, string $uploadId, array $parts): array;

    /**
     * Lista as partes já enviadas de um upload multipart em andamento.
     * Base para retomar (resume) um upload interrompido: o cliente pula as partes
     * que já subiram e reenvia apenas as faltantes.
     *
     * @return array<int, array{PartNumber: int, ETag: string, Size: int}>
     */
    public function listMultipartParts(string $bucket, string $key, string $uploadId): array;

    /**
     * Aborta um upload multipart em andamento, liberando as partes no storage.
     * Erros são ignorados silenciosamente (sessão pode já ter expirado).
     */
    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void;

    /**
     * Aplica (substitui) a lifecycle do bucket com uma regra que aborta uploads multipart
     * incompletos após N dias — rede de segurança contra sessões órfãs que ocupam espaço.
     *
     * ATENÇÃO: substitui toda a configuração de lifecycle existente no bucket.
     */
    public function putAbortIncompleteMultipartLifecycle(string $bucket, int $days = 7): void;

    /**
     * Gera uma URL pré-assinada para GET (download) de um objeto privado.
     * Útil para passar a URL diretamente a serviços externos (ex: Spalla CDN).
     *
     * @param  string  $expiry  Formato aceito pelo SDK (ex: '+2 hours', '+1 day')
     */
    public function presignGetUrl(string $bucket, string $key, string $expiry = '+2 hours'): string;

    /**
     * Abre um stream de leitura para um objeto sem descarregá-lo em disco.
     * Ideal para piping direto a outro serviço (ex: upload para Spalla CDN).
     *
     * @param  bool  $stream  Quando true, ativa `@http => ['stream' => true]` — o corpo é lido
     *                        preguiçosamente do socket, sem bufferizar o objeto inteiro em
     *                        `php://temp` (que derramaria para disco em arquivos grandes).
     *                        Use true para relay de arquivos grandes; false mantém o
     *                        comportamento seekable padrão para arquivos pequenos.
     * @return \Psr\Http\Message\StreamInterface
     */
    public function getObjectStream(string $bucket, string $key, bool $stream = false): \Psr\Http\Message\StreamInterface;

    /**
     * Remove um único objeto do bucket.
     * Erros são silenciados — o objeto pode já não existir.
     */
    public function deleteObject(string $bucket, string $key): bool;

    /**
     * Remove todos os objetos cujas chaves iniciam com o prefixo informado.
     * Retorna o número de objetos removidos.
     * Erros por objeto são silenciados individualmente.
     */
    public function deleteObjectsByPrefix(string $bucket, string $prefix): int;

    /**
     * Percorre os objetos cujas chaves iniciam com o prefixo, página a página.
     * Base da limpeza de órfãos (`attachment:purge`). Falha do provedor sobe: listagem que volta vazia por erro
     * faria a limpeza dizer "nada a fazer" com o bucket fora do ar.
     *
     * @return \Generator<int, array{Key: string, Size: int, LastModified: ?\DateTimeInterface}>
     */
    public function listObjects(string $bucket, string $prefix = ''): \Generator;
}
