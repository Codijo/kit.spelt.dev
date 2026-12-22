<?php

/*
|--------------------------------------------------------------------------
| Storage de objetos (protocolo S3: MinIO, DigitalOcean Spaces, AWS S3…)
|--------------------------------------------------------------------------
|
| Onde moram os arquivos que o cliente envia (módulo de Anexos). O disco do contêiner some a cada deploy, então
| arquivo que não vence precisa de bucket. A exportação segue no disco `exports` de config/filesystems.php: o
| arquivo dela vence em dias.
|
| Uma família só, `STORAGE_*`, descreve o storage EM USO, seja qual for o provedor: trocar de provedor é trocar
| valores, não código. A tabela por provedor está em docs/technical/object-storage.md, no repositório do kit.
|
| Sem `STORAGE_BUCKET` o produto sobe normalmente e o envio de arquivo fica desligado, com o motivo na tela.
|
*/

return [

    // `s3` = qualquer provedor que fale o protocolo S3. É o único driver.
    'driver' => env('STORAGE_DRIVER', 's3'),

    'bucket' => env('STORAGE_BUCKET'),

    // Credencial do storage, e só dele. Não reaproveite a `AWS_*` de outro serviço: no Spelt, limpar a credencial
    // de um provedor derrubou o upload que usava a mesma chave (2026-08-23).
    'key' => env('STORAGE_KEY'),
    'secret' => env('STORAGE_SECRET'),

    'region' => env('STORAGE_REGION', 'us-east-1'),

    // Endpoint REGIONAL, sem o bucket no host: o SDK prepende o bucket, e `bucket.bucket.regiao…` falha de
    // certificado. Vazio = AWS.
    'endpoint' => env('STORAGE_ENDPOINT'),

    // `true` põe o bucket no caminho (`endpoint/bucket/chave`) em vez de no host: o MinIO precisa.
    'path_style' => filter_var(env('STORAGE_PATH_STYLE', false), FILTER_VALIDATE_BOOLEAN),

    // `true` manda a ACL em cada envio (`private` ou `public-read`): é como o Spaces torna um objeto público.
    // `false` não manda ACL nenhuma: bucket da AWS nasce com ACL desligada e recusa o envio que a traz. Sem ACL, o
    // público vem de uma policy de leitura no prefixo `public/` do bucket.
    'acl' => filter_var(env('STORAGE_ACL', true), FILTER_VALIDATE_BOOLEAN),

    // Base da URL pública dos objetos (CDN ou domínio próprio na frente do bucket), já apontando para o bucket: a
    // chave é concatenada a ela. Vazio = a URL que o provedor devolve.
    'public_url' => env('STORAGE_PUBLIC_URL'),

];
