<?php

namespace Tests\Support\Storage;

use App\Contracts\Storage\BucketInterface;
use DateTimeImmutable;
use DateTimeInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * O bucket em memória dos testes: entra no lugar do `BucketInterface` e guarda o que foi enviado.
 *
 *     $bucket = InMemoryBucket::fake();          // troca o contrato e liga o storage na config
 *     // ... exercita o código ...
 *     expect($bucket->keys())->toHaveCount(1);
 *
 * É o `Storage::fake()` do contrato: o teste do produto não precisa conhecer os métodos do bucket, só perguntar o que
 * ficou lá dentro. Nada sai para a rede.
 */
class InMemoryBucket implements BucketInterface
{
    public const HOST = 'https://bucket.test';

    /** @var array<string, array{body: string, acl: string, contentType: ?string, at: DateTimeInterface}> */
    private array $objects = [];

    /** Mensagem com que o PRÓXIMO envio falha (o provedor recusando), ou null. */
    private ?string $nextPutFailure = null;

    /** Troca o contrato por um bucket em memória e deixa a config como a de um storage ligado. */
    public static function fake(): self
    {
        $bucket = new self;

        config(['storage' => [
            ...(array) config('storage'),
            'driver' => 's3', 'bucket' => 'test-bucket', 'key' => 'test-key', 'secret' => 'test-secret',
        ]]);
        app()->instance(BucketInterface::class, $bucket);

        return $bucket;
    }

    // ── O que o teste pergunta ────────────────────────────────────────────

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_keys($this->objects);
    }

    public function has(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    public function body(string $key): ?string
    {
        return $this->objects[$key]['body'] ?? null;
    }

    public function acl(string $key): ?string
    {
        return $this->objects[$key]['acl'] ?? null;
    }

    public function contentType(string $key): ?string
    {
        return $this->objects[$key]['contentType'] ?? null;
    }

    public function url(string $key): string
    {
        return self::HOST.'/'.$key;
    }

    /** Põe um objeto direto no bucket, sem passar pela aplicação: é como nasce um órfão. */
    public function plant(string $key, string $body = 'x', ?DateTimeInterface $at = null): void
    {
        $this->objects[$key] = ['body' => $body, 'acl' => 'private', 'contentType' => null, 'at' => $at ?? new DateTimeImmutable];
    }

    /** O próximo envio volta com a mensagem do provedor, como o cliente real devolve. */
    public function failNextPut(string $message = 'Access Denied'): void
    {
        $this->nextPutFailure = $message;
    }

    // ── O contrato ────────────────────────────────────────────────────────

    public function putObject(string $bucket, string $key, string $body, string $acl = 'public-read', ?string $contentType = null): array|string
    {
        if ($this->nextPutFailure !== null) {
            [$failure, $this->nextPutFailure] = [$this->nextPutFailure, null];

            return $failure;
        }

        $this->objects[$key] = ['body' => $body, 'acl' => $acl, 'contentType' => $contentType, 'at' => new DateTimeImmutable];

        return ['ObjectURL' => $this->url($key)];
    }

    public function putObjectStream(string $bucket, string $key, mixed $resource, string $acl = 'public-read'): array|string
    {
        return $this->putObject($bucket, $key, (string) stream_get_contents($resource), $acl);
    }

    public function getObject(string $bucket, string $key): string
    {
        return $this->objects[$key]['body'] ?? 'NoSuchKey';
    }

    public function downloadObject(string $bucket, string $key, string $savePath): bool
    {
        return $this->has($key) && file_put_contents($savePath, $this->objects[$key]['body']) !== false;
    }

    public function createMultipartUpload(string $bucket, string $key, string $acl = 'public-read'): string
    {
        return 'upload-'.md5($key);
    }

    public function presignUploadPart(string $bucket, string $key, string $uploadId, int $partNumber, string $expiry = '+24 hours'): string
    {
        return $this->url($key)."?uploadId={$uploadId}&partNumber={$partNumber}&X-Amz-Signature=test";
    }

    public function completeMultipartUpload(string $bucket, string $key, string $uploadId, array $parts): array
    {
        $this->plant($key);

        return ['ObjectURL' => $this->url($key)];
    }

    public function listMultipartParts(string $bucket, string $key, string $uploadId): array
    {
        return [];
    }

    public function abortMultipartUpload(string $bucket, string $key, string $uploadId): void {}

    public function putAbortIncompleteMultipartLifecycle(string $bucket, int $days = 7): void {}

    public function presignGetUrl(string $bucket, string $key, string $expiry = '+2 hours'): string
    {
        return $this->url($key).'?X-Amz-Signature=test';
    }

    public function getObjectStream(string $bucket, string $key, bool $stream = false): StreamInterface
    {
        if (! $this->has($key)) {
            throw new RuntimeException('NoSuchKey');
        }

        return Utils::streamFor($this->objects[$key]['body']);
    }

    public function deleteObject(string $bucket, string $key): bool
    {
        unset($this->objects[$key]);

        return true;
    }

    public function deleteObjectsByPrefix(string $bucket, string $prefix): int
    {
        $keys = array_filter($this->keys(), fn (string $key) => str_starts_with($key, $prefix));

        foreach ($keys as $key) {
            unset($this->objects[$key]);
        }

        return count($keys);
    }

    public function listObjects(string $bucket, string $prefix = ''): \Generator
    {
        foreach ($this->objects as $key => $object) {
            if (str_starts_with($key, $prefix)) {
                yield ['Key' => $key, 'Size' => strlen($object['body']), 'LastModified' => $object['at']];
            }
        }
    }
}
