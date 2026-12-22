<?php

namespace App\Services\Storage;

use App\Contracts\Storage\BucketInterface;
use App\Support\Storage\ObjectContentType;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Psr\Http\Message\StreamInterface;

/**
 * Cliente único do storage de objetos, para qualquer provedor que fale o protocolo S3 (MinIO, DigitalOcean Spaces,
 * AWS S3…). Veio do Spelt (`api.spelt.com.br`, 2026-12-22).
 *
 * O que distingue um provedor do outro é endpoint, região, estilo de endereço, credencial e se o bucket aceita ACL:
 * tudo dado de `config/storage.php` (`STORAGE_*`). Trocar de provedor não toca em código. Tabela por provedor em
 * docs/technical/object-storage.md, no repositório do kit.
 *
 * Em relação ao arquivo do Spelt: `STORAGE_ACL=false` tira a ACL de toda chamada (bucket da AWS com ACL desligada), a
 * policy de DEV libera só o prefixo público, e há `listObjects()`.
 *
 * 🔴 O bucket não é criado no upload. Em ambiente novo (MinIO de DEV), `php artisan storage:check --create`.
 */
class S3CompatibleBucket implements BucketInterface
{
    private ?S3Client $client = null;

    /**
     * @param  array<string, mixed>  $config  O array de `config('storage')`.
     * @param  callable|null  $handler  Handler do SDK no lugar da rede (`Aws\MockHandler`, nos testes).
     */
    public function __construct(private readonly array $config, private readonly mixed $handler = null) {}

    /**
     * Argumentos do `S3Client` para a configuração recebida.
     *
     * @return array<string, mixed>
     */
    public function clientArguments(): array
    {
        $arguments = [
            'version' => 'latest',
            'region' => ($this->config['region'] ?? null) ?: 'us-east-1',
            'credentials' => [
                'key' => (string) ($this->config['key'] ?? ''),
                'secret' => (string) ($this->config['secret'] ?? ''),
            ],
            // O SDK valida o checksum de toda resposta por padrão (when_supported) e, para isso, rebobina o corpo.
            // No download em fluxo (getObjectStream com stream = true) o corpo não rebobina e a leitura quebra com
            // "Stream is not seekable" — era o 500 no download de anexo. Valida só quando a chamada pedir.
            'response_checksum_validation' => 'when_required',
            'use_path_style_endpoint' => (bool) ($this->config['path_style'] ?? false),
        ];

        // Vazio = AWS: o SDK monta o endpoint pela região.
        if (filled($this->config['endpoint'] ?? null)) {
            $arguments['endpoint'] = $this->config['endpoint'];
        }

        if ($this->handler !== null) {
            $arguments['handler'] = $this->handler;
        }

        return $arguments;
    }

    public function putObject(string $bucket, string $key, string $body, string $acl = 'public-read', ?string $contentType = null): array|string
    {
        try {
            $result = $this->client()->putObject(array_filter([
                'Bucket' => $bucket,
                'Key' => $key,
                'Body' => $body,
                'ACL' => $this->acl($acl),
                // Sem tipo, o bucket serve application/octet-stream, e o PDF aberto pela URL vira download.
                'ContentType' => $contentType ?? ObjectContentType::detect($body),
            ], fn ($value) => $value !== null));

            return $this->withObjectUrl($result->toArray(), $bucket, $key);
        } catch (S3Exception $e) {
            return $e->getMessage();
        }
    }

    // O SDK aceita um resource no `Body` e o lê aos pedaços: o arquivo não vai inteiro para a memória.
    public function putObjectStream(string $bucket, string $key, mixed $resource, string $acl = 'public-read'): array|string
    {
        try {
            $result = $this->client()->putObject(array_filter([
                'Bucket' => $bucket,
                'Key' => $key,
                'Body' => $resource,
                'ACL' => $this->acl($acl),
            ], fn ($value) => $value !== null));

            return $this->withObjectUrl($result->toArray(), $bucket, $key);
        } catch (S3Exception $e) {
            return $e->getMessage();
        }
    }

    public function getObject(string $bucket, string $key): string
    {
        try {
            $result = $this->client()->getObject(['Bucket' => $bucket, 'Key' => $key]);

            return (string) $result['Body'];
        } catch (S3Exception $e) {
            return $e->getMessage();
        }
    }

    public function downloadObject(string $bucket, string $key, string $savePath): bool
    {
        try {
            $this->client()->getObject(['Bucket' => $bucket, 'Key' => $key, 'SaveAs' => $savePath]);

            return true;
        } catch (S3Exception) {
            return false;
        }
    }

    // =========================================================================
    // MULTIPART UPLOAD
    // =========================================================================

    public function createMultipartUpload(string $bucket, string $key, string $acl = 'public-read'): string
    {
        $result = $this->client()->createMultipartUpload(array_filter([
            'Bucket' => $bucket,
            'Key' => $key,
            'ACL' => $this->acl($acl),
        ], fn ($value) => $value !== null));

        return $result['UploadId'];
    }

    // O navegador faz PUT do pedaço na URL e guarda o ETag da resposta: o CORS do bucket precisa expor o header `ETag`.
    public function presignUploadPart(string $bucket, string $key, string $uploadId, int $partNumber, string $expiry = '+24 hours'): string
    {
        $command = $this->client()->getCommand('UploadPart', [
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
        ]);

        return (string) $this->client()->createPresignedRequest($command, $expiry)->getUri();
    }

    public function completeMultipartUpload(string $bucket, string $key, string $uploadId, array $parts): array
    {
        $result = $this->client()->completeMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $parts],
        ]);

        return $this->withObjectUrl($result->toArray(), $bucket, $key);
    }

    public function listMultipartParts(string $bucket, string $key, string $uploadId): array
    {
        $parts = [];
        $marker = 0;

        try {
            // O provedor devolve no máximo 1000 partes por página.
            do {
                $result = $this->client()->listParts([
                    'Bucket' => $bucket,
                    'Key' => $key,
                    'UploadId' => $uploadId,
                    'PartNumberMarker' => $marker,
                ]);

                foreach ($result['Parts'] ?? [] as $part) {
                    $parts[] = [
                        'PartNumber' => (int) $part['PartNumber'],
                        'ETag' => $part['ETag'],
                        'Size' => (int) ($part['Size'] ?? 0),
                    ];
                }

                $marker = (int) ($result['NextPartNumberMarker'] ?? 0);
                $isTruncated = (bool) ($result['IsTruncated'] ?? false);
            } while ($isTruncated);
        } catch (S3Exception) {
            // Sessão inexistente/expirada — sem partes para retomar
            return [];
        }

        return $parts;
    }

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void
    {
        try {
            $this->client()->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (S3Exception) {
            // Ignorar — a sessão pode já ter expirado
        }
    }

    public function putAbortIncompleteMultipartLifecycle(string $bucket, int $days = 7): void
    {
        $this->client()->putBucketLifecycleConfiguration([
            'Bucket' => $bucket,
            'LifecycleConfiguration' => [
                'Rules' => [[
                    'ID' => 'abort-incomplete-multipart',
                    'Status' => 'Enabled',
                    'Filter' => ['Prefix' => ''],
                    'AbortIncompleteMultipartUpload' => ['DaysAfterInitiation' => $days],
                ]],
            ],
        ]);
    }

    public function presignGetUrl(string $bucket, string $key, string $expiry = '+2 hours'): string
    {
        $command = $this->client()->getCommand('GetObject', ['Bucket' => $bucket, 'Key' => $key]);

        return (string) $this->client()->createPresignedRequest($command, $expiry)->getUri();
    }

    public function getObjectStream(string $bucket, string $key, bool $stream = false): StreamInterface
    {
        $params = ['Bucket' => $bucket, 'Key' => $key];

        // Relay de arquivos grandes: lê do socket sob demanda, sem bufferizar em disco.
        if ($stream) {
            $params['@http'] = ['stream' => true];
        }

        return $this->client()->getObject($params)['Body'];
    }

    // =========================================================================
    // DELEÇÃO
    // =========================================================================

    public function deleteObject(string $bucket, string $key): bool
    {
        try {
            $this->client()->deleteObject(['Bucket' => $bucket, 'Key' => $key]);

            return true;
        } catch (S3Exception) {
            return false;
        }
    }

    public function deleteObjectsByPrefix(string $bucket, string $prefix): int
    {
        $deleted = 0;

        try {
            $paginator = $this->client()->getPaginator('ListObjectsV2', ['Bucket' => $bucket, 'Prefix' => $prefix]);

            foreach ($paginator as $page) {
                $objects = $page['Contents'] ?? [];

                if (empty($objects)) {
                    continue;
                }

                $batch = array_map(fn ($object) => ['Key' => $object['Key']], $objects);

                try {
                    $this->client()->deleteObjects([
                        'Bucket' => $bucket,
                        'Delete' => ['Objects' => $batch, 'Quiet' => true],
                    ]);
                    $deleted += count($batch);
                } catch (S3Exception) {
                    // Melhor esforço — continua com os próximos
                }
            }
        } catch (S3Exception) {
            // Prefixo inexistente ou sem permissão — sem objetos para deletar
        }

        return $deleted;
    }

    public function listObjects(string $bucket, string $prefix = ''): \Generator
    {
        $paginator = $this->client()->getPaginator('ListObjectsV2', ['Bucket' => $bucket, 'Prefix' => $prefix]);

        foreach ($paginator as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                yield [
                    'Key' => (string) $object['Key'],
                    'Size' => (int) ($object['Size'] ?? 0),
                    'LastModified' => $object['LastModified'] ?? null,
                ];
            }
        }
    }

    // =========================================================================
    // BUCKET
    // =========================================================================

    /**
     * Cria o bucket se ele não existir, com leitura pública por policy SÓ do prefixo `public/`: o MinIO ignora a ACL
     * por objeto, e é a policy que faz o público valer nele. O resto do bucket segue fechado, como em produção.
     * Devolve true quando criou. Uso do `storage:check --create`.
     */
    public function createBucketIfMissing(string $bucket): bool
    {
        try {
            $this->client()->headBucket(['Bucket' => $bucket]);

            return false;
        } catch (S3Exception $e) {
            // Só a ausência do bucket (404) leva à criação. Credencial recusada (403) sobe como está: o
            // `doesBucketExist()` do SDK a lia como "não existe", e o erro aparecia como falha de criação.
            if ($e->getStatusCode() !== 404) {
                throw $e;
            }
        }

        $this->client()->createBucket(['Bucket' => $bucket]);

        $this->client()->putBucketPolicy([
            'Bucket' => $bucket,
            'Policy' => json_encode([
                'Version' => '2012-10-17',
                'Statement' => [[
                    'Effect' => 'Allow',
                    'Principal' => ['AWS' => ['*']],
                    'Action' => ['s3:GetObject'],
                    'Resource' => ["arn:aws:s3:::$bucket/".self::PUBLIC_PREFIX.'*'],
                ]],
            ]),
        ]);

        return true;
    }

    // =========================================================================

    private function client(): S3Client
    {
        return $this->client ??= new S3Client($this->clientArguments());
    }

    /**
     * A ACL que vai na chamada, ou null para não mandar nenhuma (`STORAGE_ACL=false`): bucket com ACL desligada, o
     * padrão da AWS, recusa o envio que traz `x-amz-acl` com `AccessControlListNotSupported`.
     */
    private function acl(string $acl): ?string
    {
        return ($this->config['acl'] ?? true) ? $acl : null;
    }

    /**
     * Garante a `ObjectURL` do resultado. Com `public_url` configurada, ela é a base de toda URL pública; sem ela, vale
     * a que o SDK devolve (`bucket.endpoint/chave`, ou `endpoint/bucket/chave` em path-style).
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function withObjectUrl(array $result, string $bucket, string $key): array
    {
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));

        if (filled($this->config['public_url'] ?? null)) {
            $result['ObjectURL'] = rtrim((string) $this->config['public_url'], '/').'/'.$encodedKey;
        } elseif (empty($result['ObjectURL'])) {
            $base = rtrim((string) (($this->config['endpoint'] ?? null) ?: 'https://s3.amazonaws.com'), '/');
            $result['ObjectURL'] = $base.'/'.$bucket.'/'.$encodedKey;
        }

        return $result;
    }
}
