<?php

use App\Console\Commands\Storage\CheckStorageCommand;
use App\Contracts\Storage\BucketInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Storage\InMemoryBucket;

/**
 * `storage:check` — a conferência que se roda depois de mexer em `STORAGE_*`.
 *
 * O comando recusa a configuração errada antes de chamar o provedor e, com ela certa, faz o caminho que a aplicação
 * usa. O bucket é o `InMemoryBucket`, e o `Http::fake()` faz o papel da internet abrindo as URLs dele: quem decide o
 * que abre sem assinatura é cada teste.
 */
const CST_CONFIG = [
    'driver' => 's3',
    'bucket' => 'produto',
    'key' => 'k',
    'secret' => 's',
    'region' => 'nyc3',
    'endpoint' => 'https://nyc3.digitaloceanspaces.com',
    'path_style' => false,
    'acl' => true,
    'public_url' => null,
];

/**
 * A internet de mentira: URL assinada abre sempre; sem assinatura, só o que `$open` deixar.
 *
 * @param  callable(string): bool  $open  recebe a chave do objeto
 */
function cstInternet(InMemoryBucket $bucket, callable $open): void
{
    Http::fake(function (Request $request) use ($bucket, $open) {
        $key = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        $signed = str_contains($request->url(), 'X-Amz-Signature=');

        return $bucket->has($key) && ($signed || $open($key))
            ? Http::response($bucket->body($key), 200)
            : Http::response('AccessDenied', 403);
    });
}

function cstBucket(array $config = []): InMemoryBucket
{
    $bucket = InMemoryBucket::fake();
    config(['storage' => [...CST_CONFIG, ...$config]]);

    return $bucket;
}

it('passa quando a sonda faz o caminho inteiro, com o privado fechado e o público aberto, e não deixa nada no bucket', function () {
    $bucket = cstBucket();
    cstInternet($bucket, fn (string $key) => str_starts_with($key, BucketInterface::PUBLIC_PREFIX));

    $this->artisan('storage:check')
        ->expectsOutputToContain('OK    Envio privado')
        ->expectsOutputToContain('OK    Leitura')
        ->expectsOutputToContain('OK    URL pré-assinada')
        ->expectsOutputToContain('OK    Objeto privado recusado sem assinatura')
        ->expectsOutputToContain('OK    Envio público aberto pela URL gravada')
        ->expectsOutputToContain('OK    Listagem')
        ->expectsOutputToContain('OK    Exclusão')
        ->assertSuccessful();

    expect($bucket->keys())->toBe([]);
});

it('falha quando o objeto privado abre sem assinatura: o bucket inteiro está público', function () {
    $bucket = cstBucket();
    cstInternet($bucket, fn () => true);

    $this->artisan('storage:check')
        // Uma expectativa por linha de saída: duas na mesma linha, e a segunda nunca é satisfeita.
        ->expectsOutputToContain('abriu sem assinatura: o bucket inteiro está público')
        ->expectsOutputToContain('OK    Exclusão')
        ->assertFailed();

    expect($bucket->keys())->toBe([]);
});

it('falha quando o objeto público não abre pela URL gravada, e diz o que conferir conforme a ACL', function (bool $acl, string $hint) {
    $bucket = cstBucket(['acl' => $acl]);
    cstInternet($bucket, fn () => false);

    $this->artisan('storage:check')
        ->expectsOutputToContain($hint)
        ->expectsOutputToContain('OK    Exclusão')
        ->assertFailed();

    expect($bucket->keys())->toBe([]);
})->with([
    'com ACL por objeto' => [true, '/public.txt. O provedor aceita ACL `public-read`?'],
    'sem ACL (AWS)' => [false, '/public.txt. Com STORAGE_ACL=false o público vem de policy: o bucket libera a leitura de `public/*`?'],
]);

it('--skip-public passa sem leitura pública no bucket: o produto em que todo arquivo é privado', function () {
    $bucket = cstBucket();
    cstInternet($bucket, fn () => false);

    $this->artisan('storage:check', ['--skip-public' => true])
        ->expectsOutputToContain('PULADO Envio público')
        ->expectsOutputToContain('OK    Listagem')
        ->assertSuccessful();

    expect($bucket->keys())->toBe([]);
});

it('erro do provedor sai como causa, não como a resposta crua, e a sonda para no primeiro envio', function (string $raw, string $cause) {
    $bucket = cstBucket();
    $bucket->failNextPut('Error executing "PutObject" on "https://produto.nyc3…"; <Error><Code>'.$raw.'</Code><Message>…</Message></Error>');
    Http::fake();

    $this->artisan('storage:check')
        ->expectsOutputToContain("FALHA Envio privado: {$raw}: {$cause}")
        ->doesntExpectOutputToContain('<Error>')
        ->assertFailed();

    Http::assertNothingSent();
    expect($bucket->keys())->toBe([]);
})->with([
    'segredo errado' => ['SignatureDoesNotMatch', 'o provedor recusou a assinatura'],
    'bucket da AWS com ACL desligada' => ['AccessControlListNotSupported', 'o bucket não aceita ACL por objeto'],
]);

it('recusa a configuração errada antes de chamar o provedor, sem imprimir credencial', function () {
    $bucket = cstBucket(['key' => 'chave-que-nao-aparece', 'endpoint' => 'https://produto.nyc3.digitaloceanspaces.com']);
    Http::fake();

    $this->artisan('storage:check')
        ->expectsOutputToContain('STORAGE_ENDPOINT traz o bucket no host')
        ->doesntExpectOutputToContain('chave-que-nao-aparece')
        ->assertFailed();

    Http::assertNothingSent();
    expect($bucket->keys())->toBe([]);
});

it('aponta cada problema de configuração', function (array $override, string $expected) {
    expect(implode(' ', CheckStorageCommand::configProblems([...CST_CONFIG, ...$override])))->toContain($expected);
})->with([
    'bucket vazio' => [['bucket' => ''], 'STORAGE_BUCKET está vazio'],
    'endpoint com o bucket no host' => [['endpoint' => 'https://produto.nyc3.digitaloceanspaces.com'], 'traz o bucket no host'],
    'endpoint sem esquema' => [['endpoint' => 'nyc3.digitaloceanspaces.com'], 'STORAGE_ENDPOINT não é uma URL'],
    'credencial vazia' => [['secret' => null], 'STORAGE_KEY ou STORAGE_SECRET'],
    'URL pública sem esquema' => [['public_url' => 'arquivos.produto.com.br'], 'STORAGE_PUBLIC_URL não é uma URL'],
    'driver desconhecido' => [['driver' => 'local'], 'STORAGE_DRIVER desconhecido'],
]);

it('não acusa nada nas configurações da tabela de provedores', function (array $override) {
    expect(CheckStorageCommand::configProblems([...CST_CONFIG, ...$override]))->toBe([]);
})->with([
    'Spaces' => [[]],
    'AWS, sem endpoint e sem ACL' => [['endpoint' => null, 'region' => 'us-east-1', 'acl' => false]],
    'MinIO de DEV' => [['endpoint' => 'http://infra-s3:9000', 'bucket' => 's3.spelt.dev', 'path_style' => true]],
]);

it('--create não cria bucket em produção', function () {
    $bucket = cstBucket();
    Http::fake();
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('storage:check', ['--create' => true])
        ->expectsOutputToContain('--create não roda em produção')
        ->assertFailed();

    Http::assertNothingSent();
    expect($bucket->keys())->toBe([]);
});
