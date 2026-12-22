<?php

/**
 * O `S3CompatibleBucket`: um cliente só para todo provedor que fala S3. O que muda de um provedor para outro é
 * configuração (`STORAGE_*`), e este arquivo trava as peças dela:
 *
 *  - a URL gravada de cada objeto público, por provedor (é ela que vai para o banco);
 *  - a ACL: mandada em cada envio, ou em nenhum (`STORAGE_ACL=false`, o bucket da AWS com ACL desligada);
 *  - o que as envs viram em `config('storage')`, e que nenhuma credencial de outro serviço entra nele;
 *  - o mapeamento `STORAGE_DRIVER` → cliente.
 *
 * As chamadas ao provedor param no `Aws\MockHandler`: nada sai para a rede.
 */

use App\Contracts\Storage\BucketInterface;
use App\Providers\AppServiceProvider;
use App\Services\Storage\S3CompatibleBucket;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;

/** Configuração de cada provedor, como fica com as envs da tabela de docs/technical/object-storage.md. */
const SCB_PROVIDERS = [
    'minio' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => 'http://infra-s3:9000', 'path_style' => true, 'acl' => true],
    'spaces' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'nyc3', 'endpoint' => 'https://nyc3.digitaloceanspaces.com', 'path_style' => false, 'acl' => true],
    'aws' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => null, 'path_style' => false, 'acl' => false],
];

/** As envs que `config/storage.php` lê, e a credencial da AWS de outro serviço, que ele não pode ler. */
const SCB_ENV_NAMES = [
    'STORAGE_DRIVER', 'STORAGE_BUCKET', 'STORAGE_KEY', 'STORAGE_SECRET', 'STORAGE_REGION', 'STORAGE_ENDPOINT',
    'STORAGE_PATH_STYLE', 'STORAGE_ACL', 'STORAGE_PUBLIC_URL',
    'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY',
];

/** PNG de 1×1, para o tipo sair do conteúdo. */
const SCB_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

/**
 * `config/storage.php` avaliado com o ambiente trocado pelas variáveis recebidas, e só elas. O `env()` lê `$_SERVER`,
 * `$_ENV` e `getenv()`: as três fontes são limpas e devolvidas no fim. Não reaproveite a ideia para config que a
 * aplicação já carregou: ali vale `config([...])`.
 *
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function scbConfigFromEnv(array $env): array
{
    $saved = [];

    foreach (SCB_ENV_NAMES as $name) {
        $saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
    }

    foreach ($env as $name => $value) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    try {
        return require config_path('storage.php');
    } finally {
        foreach ($saved as $name => [$server, $envValue, $process]) {
            unset($_SERVER[$name], $_ENV[$name]);

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }

            if ($envValue !== null) {
                $_ENV[$name] = $envValue;
            }

            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }
    }
}

// ─── URL gravada, por provedor ──────────────────────────────────────────────

it('grava a URL do objeto no formato de cada provedor', function (string $provider, string $bucket, string $expected) {
    $handler = new MockHandler([new Result([])]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS[$provider], $handler);

    $result = $storage->putObject($bucket, 'public/01J/avatar/logo.png', base64_decode(SCB_PNG));

    expect($result)->toBeArray()
        ->and($result['ObjectURL'])->toBe($expected);
})->with([
    'MinIO, com o bucket no caminho' => ['minio', 's3.spelt.dev', 'http://infra-s3:9000/s3.spelt.dev/public/01J/avatar/logo.png'],
    'DigitalOcean Spaces' => ['spaces', 'produto', 'https://produto.nyc3.digitaloceanspaces.com/public/01J/avatar/logo.png'],
    'AWS' => ['aws', 'produto', 'https://produto.s3.amazonaws.com/public/01J/avatar/logo.png'],
]);

it('com STORAGE_PUBLIC_URL, toda URL gravada sai dela, seja qual for o provedor', function () {
    $handler = new MockHandler([new Result([]), new Result(['Location' => 'https://produto.nyc3.digitaloceanspaces.com/a/b.mp4'])]);
    $storage = new S3CompatibleBucket([...SCB_PROVIDERS['spaces'], 'public_url' => 'https://arquivos.produto.com.br/'], $handler);

    expect($storage->putObject('produto', 'public/01J/foto de capa.png', 'x')['ObjectURL'])
        ->toBe('https://arquivos.produto.com.br/public/01J/foto%20de%20capa.png')
        ->and($storage->completeMultipartUpload('produto', 'a/b.mp4', 'upload-1', [['PartNumber' => 1, 'ETag' => 'e']])['ObjectURL'])
        ->toBe('https://arquivos.produto.com.br/a/b.mp4');
});

// ─── O que vai na chamada ───────────────────────────────────────────────────

it('envia a ACL pedida e o tipo lido do conteúdo; texto fica sem tipo', function () {
    $handler = new MockHandler([new Result([]), new Result([]), new Result([])]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['spaces'], $handler);

    $storage->putObject('produto', 'logo.png', base64_decode(SCB_PNG));
    expect($handler->getLastCommand()->toArray())->toMatchArray(['Bucket' => 'produto', 'Key' => 'logo.png', 'ACL' => 'public-read', 'ContentType' => 'image/png']);

    $storage->putObject('produto', 'nota.txt', 'texto', 'private');
    expect($handler->getLastCommand()->toArray())->toMatchArray(['ACL' => 'private'])->not->toHaveKey('ContentType');

    $storage->putObject('produto', 'nota.pdf', 'texto', 'private', 'application/pdf');
    expect($handler->getLastCommand()['ContentType'])->toBe('application/pdf');
});

// Bucket novo da AWS nasce com ACL desligada e recusa o envio que traz `x-amz-acl`.
it('com STORAGE_ACL=false nenhuma chamada leva ACL: envio, envio em fluxo e multipart', function () {
    $handler = new MockHandler([new Result([]), new Result([]), new Result([]), new Result(['UploadId' => 'u'])]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['aws'], $handler);

    $storage->putObject('produto', 'private/a.pdf', 'x', 'private');
    expect($handler->getLastCommand()->toArray())->not->toHaveKey('ACL');

    $storage->putObject('produto', 'public/a.png', 'x', 'public-read');
    expect($handler->getLastCommand()->toArray())->not->toHaveKey('ACL');

    $stream = fopen('php://memory', 'r+');
    fwrite($stream, 'x');
    rewind($stream);
    $storage->putObjectStream('produto', 'private/b.bin', $stream, 'private');
    expect($handler->getLastCommand()->toArray())->not->toHaveKey('ACL');

    $storage->createMultipartUpload('produto', 'private/video.mp4', 'private');
    expect($handler->getLastCommand()->toArray())->not->toHaveKey('ACL');
});

it('SVG não recebe tipo de imagem: o kit não tem sanitizador, e SVG servido como imagem é documento ativo', function () {
    $handler = new MockHandler([new Result([])]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['spaces'], $handler);

    $storage->putObject('produto', 'public/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expect($handler->getLastCommand()->toArray())->not->toHaveKey('ContentType');
});

it('devolve a mensagem do provedor quando o envio é recusado, sem lançar', function () {
    $handler = new MockHandler([fn (CommandInterface $command) => new S3Exception('Access Denied', $command)]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['aws'], $handler);

    expect($storage->putObject('produto', 'logo.png', 'x'))->toBe('Access Denied');
});

it('assina a URL de leitura no host do provedor configurado', function () {
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['spaces'], new MockHandler);

    expect($storage->presignGetUrl('produto', 'private/01J/anexo.pdf', '+5 minutes'))
        ->toStartWith('https://produto.nyc3.digitaloceanspaces.com/private/01J/anexo.pdf?')
        ->toContain('X-Amz-Signature=');
});

it('lista os objetos do prefixo percorrendo todas as páginas', function () {
    $handler = new MockHandler([
        new Result(['IsTruncated' => true, 'NextContinuationToken' => 't', 'Contents' => [['Key' => 'private/a.pdf', 'Size' => 10]]]),
        new Result(['IsTruncated' => false, 'Contents' => [['Key' => 'private/b.pdf', 'Size' => 20]]]),
    ]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['minio'], $handler);

    $objects = iterator_to_array($storage->listObjects('s3.spelt.dev', 'private/'), false);

    expect(array_column($objects, 'Key'))->toBe(['private/a.pdf', 'private/b.pdf'])
        ->and(array_column($objects, 'Size'))->toBe([10, 20])
        ->and($handler->getLastCommand()->toArray())->toMatchArray(['Prefix' => 'private/', 'ContinuationToken' => 't']);
});

it('falha de listagem sobe: bucket fora do ar não pode parecer bucket vazio', function () {
    $handler = new MockHandler([fn (CommandInterface $command) => new S3Exception('Service Unavailable', $command)]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['spaces'], $handler);

    iterator_to_array($storage->listObjects('produto', 'private/'));
})->throws(S3Exception::class);

it('monta o cliente pela configuração: endpoint só quando há, e path-style só quando pedido', function () {
    expect((new S3CompatibleBucket(SCB_PROVIDERS['aws']))->clientArguments())
        ->not->toHaveKey('endpoint')
        ->toMatchArray(['region' => 'us-east-1', 'use_path_style_endpoint' => false, 'response_checksum_validation' => 'when_required']);

    expect((new S3CompatibleBucket(SCB_PROVIDERS['minio']))->clientArguments())
        ->toMatchArray(['endpoint' => 'http://infra-s3:9000', 'use_path_style_endpoint' => true, 'credentials' => ['key' => 'k', 'secret' => 's']]);
});

// ─── Bucket (storage:check --create) ────────────────────────────────────────

it('cria o bucket só quando ele não existe, com leitura pública apenas do prefixo public/', function () {
    $missing = fn (CommandInterface $command) => new S3Exception('Not Found', $command, ['code' => 'NotFound', 'response' => new Response(404)]);
    $handler = new MockHandler([$missing, new Result([]), new Result([])]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['minio'], $handler);

    expect($storage->createBucketIfMissing('s3.spelt.dev'))->toBeTrue()
        ->and($handler->getLastCommand()->getName())->toBe('PutBucketPolicy')
        ->and($handler->count())->toBe(0);

    $policy = json_decode($handler->getLastCommand()['Policy'], true);
    expect($policy['Statement'][0]['Resource'])->toBe(['arn:aws:s3:::s3.spelt.dev/'.BucketInterface::PUBLIC_PREFIX.'*'])
        ->and($policy['Statement'][0]['Action'])->toBe(['s3:GetObject']);

    $existing = new S3CompatibleBucket(SCB_PROVIDERS['minio'], $handler = new MockHandler([new Result([])]));
    expect($existing->createBucketIfMissing('s3.spelt.dev'))->toBeFalse()
        ->and($handler->getLastCommand()->getName())->toBe('HeadBucket');
});

it('credencial recusada não vira tentativa de criar o bucket', function () {
    $denied = fn (CommandInterface $command) => new S3Exception('SignatureDoesNotMatch', $command, ['code' => 'SignatureDoesNotMatch', 'response' => new Response(403)]);
    $handler = new MockHandler([$denied]);
    $storage = new S3CompatibleBucket(SCB_PROVIDERS['minio'], $handler);

    expect(fn () => $storage->createBucketIfMissing('s3.spelt.dev'))->toThrow(S3Exception::class, 'SignatureDoesNotMatch')
        ->and($handler->getLastCommand()->getName())->toBe('HeadBucket');
});

// ─── STORAGE_DRIVER → cliente ───────────────────────────────────────────────

it('resolve o cliente S3 para s3 e para driver vazio', function (?string $driver) {
    expect(AppServiceProvider::resolveBucketAdapter(['driver' => $driver]))->toBeInstanceOf(S3CompatibleBucket::class);
})->with(['s3', '', null]);

it('recusa driver desconhecido em vez de cair num provedor qualquer', function () {
    AppServiceProvider::resolveBucketAdapter(['driver' => 'local']);
})->throws(InvalidArgumentException::class, 'STORAGE_DRIVER desconhecido');

it('o container entrega o cliente S3 a quem pede o contrato', function () {
    expect(app(BucketInterface::class))->toBeInstanceOf(S3CompatibleBucket::class);
});

// ─── Env → config ───────────────────────────────────────────────────────────

it('as envs STORAGE_* descrevem o storage sozinhas', function () {
    $config = scbConfigFromEnv([
        'STORAGE_DRIVER' => 's3',
        'STORAGE_BUCKET' => 'produto',
        'STORAGE_KEY' => 'a-key',
        'STORAGE_SECRET' => 'o-secret',
        'STORAGE_REGION' => 'nyc3',
        'STORAGE_ENDPOINT' => 'https://nyc3.digitaloceanspaces.com',
        'STORAGE_PUBLIC_URL' => 'https://arquivos.produto.com.br',
    ]);

    expect($config)->toBe([
        'driver' => 's3',
        'bucket' => 'produto',
        'key' => 'a-key',
        'secret' => 'o-secret',
        'region' => 'nyc3',
        'endpoint' => 'https://nyc3.digitaloceanspaces.com',
        'path_style' => false,
        'acl' => true,
        'public_url' => 'https://arquivos.produto.com.br',
    ]);
});

it('sem env nenhuma o storage fica desligado, sem erro: quem já usa o kit não percebe a mudança', function () {
    expect(scbConfigFromEnv([]))->toMatchArray([
        'driver' => 's3', 'bucket' => null, 'key' => null, 'secret' => null, 'endpoint' => null,
        'region' => 'us-east-1', 'path_style' => false, 'acl' => true,
    ]);
});

// No Spelt, o storage usava a credencial da AWS de outro serviço, e limpar a AWS derrubou o upload (2026-08-23).
it('credencial AWS_* no ambiente não vira credencial do storage', function () {
    $config = scbConfigFromEnv(['AWS_ACCESS_KEY_ID' => 'aws-key', 'AWS_SECRET_ACCESS_KEY' => 'aws-secret']);

    expect($config)->toMatchArray(['key' => null, 'secret' => null]);
});

it('STORAGE_PATH_STYLE e STORAGE_ACL leem verdadeiro e falso escritos como texto', function (string $value, bool $expected) {
    $config = scbConfigFromEnv(['STORAGE_PATH_STYLE' => $value, 'STORAGE_ACL' => $value]);

    expect($config['path_style'])->toBe($expected)
        ->and($config['acl'])->toBe($expected);
})->with([['true', true], ['1', true], ['false', false], ['0', false]]);
