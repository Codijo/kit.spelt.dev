<?php

namespace App\Console\Commands\Storage;

use App\Contracts\Storage\BucketInterface;
use App\Services\Storage\S3CompatibleBucket;
use Aws\S3\Exception\S3Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Conferência do storage de objetos depois de mexer em `STORAGE_*` (troca de env, de provedor, ambiente novo).
 * Veio do Spelt.
 *
 * ── Por que isto existe ───────────────────────────────────────────────────
 *
 * Storage mal configurado passa pelo deploy e só aparece no primeiro upload de um cliente. No Spelt foram dois
 * incidentes no mesmo dia (2026-08-23): bucket vazio e endpoint com o bucket no host. Aqui a configuração é conferida
 * antes de qualquer chamada, e depois um objeto de sonda faz o caminho inteiro que a aplicação usa.
 *
 * ── O que a sonda prova ───────────────────────────────────────────────────
 *
 *  1. envio privado, leitura e URL pré-assinada: a credencial grava e lê;
 *  2. o objeto PRIVADO aberto sem assinatura é recusado: acusa bucket inteiro público, que entregaria o arquivo de
 *     um cliente a quem tivesse o link;
 *  3. envio público aberto pela URL gravada: acusa provedor que não aceita ACL, policy ausente no prefixo `public/`
 *     ou `STORAGE_PUBLIC_URL` apontando para outro lugar;
 *  4. listagem e exclusão: a limpeza de órfãos e a eliminação da conta dependem das duas.
 *
 * Nunca imprime credencial: só diz se está definida.
 */
class CheckStorageCommand extends Command
{
    protected $signature = 'storage:check
        {--create : Cria o bucket se ele não existir, com leitura pública só do prefixo public/ (ambiente novo de DEV)}
        {--skip-public : Pula o envio público, para o produto em que todo uso do AttachmentCatalog é privado}';

    protected $description = 'Confere a configuração do storage de objetos e faz envio, leitura, listagem e exclusão de um objeto de sonda no bucket.';

    private const PROBE_DIR = '_storage-check';

    /** Código de erro do provedor => o que ele quer dizer em termos das envs. */
    private const HINTS = [
        'SignatureDoesNotMatch' => 'o provedor recusou a assinatura: STORAGE_SECRET não é o segredo desta STORAGE_KEY.',
        'InvalidAccessKeyId' => 'STORAGE_KEY não existe neste provedor.',
        'AccessControlListNotSupported' => 'o bucket não aceita ACL por objeto (padrão da AWS): declare STORAGE_ACL=false e libere a leitura de `public/*` por policy.',
        'NoSuchBucket' => 'o bucket de STORAGE_BUCKET não existe neste provedor.',
    ];

    public function handle(): int
    {
        $config = (array) config('storage');

        $this->table(['Configuração', 'Valor'], [
            ['driver', (string) ($config['driver'] ?? '')],
            ['endpoint', filled($config['endpoint'] ?? null) ? $config['endpoint'] : '(vazio: AWS)'],
            ['region', (string) ($config['region'] ?? '')],
            ['bucket', (string) ($config['bucket'] ?? '')],
            ['path_style', ($config['path_style'] ?? false) ? 'true' : 'false'],
            ['acl', ($config['acl'] ?? true) ? 'true (ACL em cada envio)' : 'false (público por policy)'],
            ['public_url', filled($config['public_url'] ?? null) ? $config['public_url'] : '(vazio: a URL do provedor)'],
            ['key', filled($config['key'] ?? null) ? 'definida' : 'vazia'],
            ['secret', filled($config['secret'] ?? null) ? 'definida' : 'vazia'],
        ]);

        if ($problems = self::configProblems($config)) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        $storage = app(BucketInterface::class);
        $bucket = (string) $config['bucket'];

        if ($this->option('create') && ! $this->createBucket($storage, $bucket)) {
            return self::FAILURE;
        }

        return $this->probe($storage, $bucket, (bool) ($config['acl'] ?? true), (bool) $this->option('skip-public'))
            ? self::SUCCESS
            : self::FAILURE;
    }

    /**
     * O que está errado na configuração, antes de qualquer chamada ao provedor.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, string>
     */
    public static function configProblems(array $config): array
    {
        $problems = [];
        $bucket = strtolower(trim((string) ($config['bucket'] ?? '')));

        if ((($config['driver'] ?? null) ?: 's3') !== 's3') {
            $problems[] = "STORAGE_DRIVER desconhecido: [{$config['driver']}]. Use `s3`.";
        }

        if ($bucket === '') {
            $problems[] = 'STORAGE_BUCKET está vazio.';
        }

        if (blank($config['key'] ?? null) || blank($config['secret'] ?? null)) {
            $problems[] = 'STORAGE_KEY ou STORAGE_SECRET está vazio.';
        }

        if (filled($config['endpoint'] ?? null)) {
            $host = strtolower((string) parse_url((string) $config['endpoint'], PHP_URL_HOST));

            if ($host === '') {
                $problems[] = 'STORAGE_ENDPOINT não é uma URL (falta `https://`?).';
            } elseif ($bucket !== '' && str_starts_with($host, $bucket.'.')) {
                // O SDK prepende o bucket ao host: `spelt.spelt.nyc3…` e falha de certificado.
                $problems[] = "STORAGE_ENDPOINT traz o bucket no host ({$host}). Use o endpoint regional, sem o bucket.";
            }
        }

        if (filled($config['public_url'] ?? null) && blank(parse_url((string) $config['public_url'], PHP_URL_HOST))) {
            $problems[] = 'STORAGE_PUBLIC_URL não é uma URL (falta `https://`?).';
        }

        return $problems;
    }

    private function createBucket(BucketInterface $storage, string $bucket): bool
    {
        if (app()->isProduction()) {
            $this->error('--create não roda em produção: crie o bucket no painel do provedor, com a policy descrita em docs/technical/object-storage.md.');

            return false;
        }

        if (! $storage instanceof S3CompatibleBucket) {
            $this->error('--create só existe para o cliente S3.');

            return false;
        }

        try {
            $this->info($storage->createBucketIfMissing($bucket) ? "Bucket [{$bucket}] criado." : "Bucket [{$bucket}] já existe.");
        } catch (S3Exception $e) {
            // O 403 da consulta ao bucket (HEAD) vem sem corpo, e portanto sem o motivo: a sonda, logo abaixo, diz qual é.
            if ($e->getStatusCode() !== 403) {
                $this->error('Criação do bucket falhou: '.$this->explain($e->getMessage()));

                return false;
            }

            $this->warn("O provedor recusou a consulta ao bucket [{$bucket}] (403). Nada foi criado.");
        }

        return true;
    }

    private function probe(BucketInterface $storage, string $bucket, bool $acl, bool $skipPublic): bool
    {
        $run = strtolower((string) Str::ulid());
        $privateKey = BucketInterface::PRIVATE_PREFIX.self::PROBE_DIR."/{$run}/private.txt";
        $publicKey = BucketInterface::PUBLIC_PREFIX.self::PROBE_DIR."/{$run}/public.txt";
        $body = 'storage:check '.now()->toIso8601String();
        $privateUrl = null;

        $ok = $this->step('Envio privado', function () use ($storage, $bucket, $privateKey, $body, &$privateUrl) {
            $result = $storage->putObject($bucket, $privateKey, $body, 'private');

            if (! is_array($result)) {
                return $result;
            }

            $privateUrl = $result['ObjectURL'] ?? null;

            return null;
        });

        // Sem o primeiro envio não há o que ler nem o que apagar.
        if (! $ok) {
            return false;
        }

        try {
            $ok = $this->step('Leitura', fn () => $storage->getObject($bucket, $privateKey) === $body
                ? null
                : 'o conteúdo lido não é o enviado.');

            $ok = $ok && $this->step('URL pré-assinada', function () use ($storage, $bucket, $privateKey, $body) {
                $response = Http::timeout(15)->get($storage->presignGetUrl($bucket, $privateKey, '+5 minutes'));

                return $response->successful() && $response->body() === $body ? null : 'HTTP '.$response->status().'.';
            });

            $ok = $ok && $this->step('Objeto privado recusado sem assinatura', function () use ($privateUrl) {
                if (blank($privateUrl)) {
                    return 'o envio não devolveu a URL do objeto.';
                }

                return Http::timeout(15)->get($privateUrl)->successful()
                    ? "{$privateUrl} abriu sem assinatura: o bucket inteiro está público. A leitura pública é só do prefixo `public/`."
                    : null;
            });

            if ($skipPublic) {
                $this->line('PULADO Envio público aberto pela URL gravada (--skip-public)');
            }

            $ok = $ok && ($skipPublic || $this->step('Envio público aberto pela URL gravada', function () use ($storage, $bucket, $publicKey, $body, $acl) {
                $result = $storage->putObject($bucket, $publicKey, $body, 'public-read');

                if (! is_array($result)) {
                    return $result;
                }

                $response = Http::timeout(15)->get($result['ObjectURL']);

                if ($response->successful() && $response->body() === $body) {
                    return null;
                }

                return "HTTP {$response->status()} em {$result['ObjectURL']}. ".($acl
                    ? 'O provedor aceita ACL `public-read`? No MinIO, o bucket tem a policy de `public/*` (`storage:check --create`)?'
                    : 'Com STORAGE_ACL=false o público vem de policy: o bucket libera a leitura de `public/*`?')
                    .' A STORAGE_PUBLIC_URL aponta para este bucket?';
            }));

            $ok = $ok && $this->step('Listagem', function () use ($storage, $bucket, $run, $privateKey) {
                $prefix = BucketInterface::PRIVATE_PREFIX.self::PROBE_DIR."/{$run}/";

                foreach ($storage->listObjects($bucket, $prefix) as $object) {
                    if ($object['Key'] === $privateKey) {
                        return null;
                    }
                }

                return 'o objeto enviado não apareceu na listagem do prefixo.';
            });
        } finally {
            $deleted = $this->step('Exclusão', fn () => $storage->deleteObject($bucket, $privateKey) && $storage->deleteObject($bucket, $publicKey)
                ? null
                : 'confira o que sobrou em '.self::PROBE_DIR.'/ nos dois prefixos.');
        }

        return $ok && $deleted;
    }

    /** Roda um passo da sonda: o callback devolve null quando passou, ou o motivo da falha. */
    private function step(string $label, callable $callback): bool
    {
        try {
            $failure = $callback();
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }

        if ($failure === null) {
            $this->info("OK    {$label}");

            return true;
        }

        $this->error("FALHA {$label}: ".$this->explain($failure));

        return false;
    }

    /** Troca a resposta crua do provedor pela causa, quando o código do erro é conhecido. */
    private function explain(string $failure): string
    {
        foreach (self::HINTS as $code => $hint) {
            if (str_contains($failure, $code)) {
                return "{$code}: {$hint}";
            }
        }

        return $failure;
    }
}
