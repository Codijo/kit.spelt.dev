# Storage de objetos e Anexos

> **Data:** 2026-12-22 · **Escopo:** `code/api` e `code/platform` · **Origem:** o cliente de storage do Spelt
> (`api.spelt.com.br/docs/technical/object-storage.md`), trazido para o kit com um módulo de Anexos por cima
> **Para quem:** quem vai fazer o produto aceitar arquivo do cliente, configurar o bucket de um ambiente ou trocar de
> provedor. Roteiro que entregou a peça: `docs/todo/2026-12-22-storage-s3-compativel-e-modulo-de-anexos.md`.

---

## 1. O que o kit entrega

| Camada | Peça | O que resolve |
|---|---|---|
| Storage | `BucketInterface` + `S3CompatibleBucket` + `config/storage.php` | Um cliente para qualquer provedor que fale S3. Trocar de provedor é trocar env |
| Conferência | `php artisan storage:check` | Configuração errada aparece antes do primeiro upload de um cliente |
| Anexos | `AttachmentCatalog` + `AttachmentService` + `/api/file/attachments` | O produto declara onde aceita arquivo; envio, limite, download, limpeza e eliminação da conta vêm prontos |
| Tela | `<x-shared.attachments type="…" owner="…" />` | O cartão de arquivos na Platform |

**Provedores homologados:** MinIO em DEV; DigitalOcean Spaces e AWS S3 em produção.

⚠️ O Spaces roda em produção no Spelt com este cliente. A AWS não foi exercitada contra um bucket real nesta entrega:
os testes travam o formato da chamada (`Aws\MockHandler`), e o caminho sem ACL foi conferido no MinIO. A conferência
de verdade é o `storage:check` no bucket de quem adotar.

---

## 2. As envs

Lidas só em `config/storage.php`; o resto do código usa `config('storage.*')`.

| Env | O que é | MinIO (DEV) | DigitalOcean Spaces | AWS S3 |
|---|---|---|---|---|
| `STORAGE_DRIVER` | Protocolo. Só existe `s3` | `s3` | `s3` | `s3` |
| `STORAGE_BUCKET` | Bucket em uso. Vazio = envio de arquivo desligado | nome | nome do Space | nome |
| `STORAGE_KEY` / `STORAGE_SECRET` | Credencial do storage, e só dele | do MinIO | chave do Space, com escrita | de um usuário IAM do bucket |
| `STORAGE_REGION` | Região da assinatura | `us-east-1` | a do Space (`nyc3`) | a do bucket (`us-east-1`, `sa-east-1`…) |
| `STORAGE_ENDPOINT` | Endpoint **regional, sem o bucket no host**. Vazio = AWS | `http://infra-s3:9000` | `https://nyc3.digitaloceanspaces.com` | vazio |
| `STORAGE_PATH_STYLE` | `true` põe o bucket no caminho, não no host | `true` | `false` | `false` |
| `STORAGE_ACL` | `true` manda ACL em cada envio; `false` não manda nenhuma | `true` | `true` | `false` |
| `STORAGE_PUBLIC_URL` | Base da URL pública gravada (CDN ou domínio próprio), já apontando para o bucket. Vazio = a URL do provedor | vazio | opcional | opcional |

### Como o público funciona em cada provedor

Todo objeto público mora sob `public/`; o resto, sob `private/`. O que muda é quem abre o prefixo.

| Provedor | Quem torna `public/*` legível | O que configurar no bucket |
|---|---|---|
| MinIO | Policy do bucket (o MinIO ignora ACL por objeto) | `php artisan storage:check --create` cria o bucket e a policy |
| Spaces | A ACL `public-read` de cada objeto (`STORAGE_ACL=true`) | Nada. Listagem de arquivos do Space em "Restrito" |
| AWS | Policy do bucket (`STORAGE_ACL=false`: o bucket nasce com ACL desligada e recusa o envio que traz `x-amz-acl`) | A policy abaixo e o Block Public Access ajustado |

### AWS: o que criar

1. Bucket com **Object Ownership = Bucket owner enforced** (o padrão: ACLs desligadas).
2. Em **Block Public Access**, desligar só o que impede policy pública (`BlockPublicPolicy` e
   `RestrictPublicBuckets`). As duas opções de ACL seguem ligadas.
3. **Bucket policy**: leitura pública só do prefixo `public/`.

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [{
       "Sid": "PublicReadOfPublicPrefix",
       "Effect": "Allow",
       "Principal": "*",
       "Action": "s3:GetObject",
       "Resource": "arn:aws:s3:::NOME-DO-BUCKET/public/*"
     }]
   }
   ```

4. Usuário IAM só para o storage, com `s3:PutObject`, `s3:GetObject` e `s3:DeleteObject` em
   `arn:aws:s3:::NOME-DO-BUCKET/*` e `s3:ListBucket` em `arn:aws:s3:::NOME-DO-BUCKET`. A chave dele vai em
   `STORAGE_KEY`/`STORAGE_SECRET`.

Produto que não usa arquivo público (todo uso do catálogo com `public => false`) pula os passos 2 e 3 e confere com
`php artisan storage:check --skip-public`.

### URL gravada, por configuração

A `ObjectURL` devolvida por `putObject()` é o que o anexo público grava no banco (`file_attachments.url`).

| Configuração | URL de `public/attachments/01J/avatar/01K/01M.png` no bucket `produto` |
|---|---|
| MinIO (`STORAGE_PATH_STYLE=true`) | `http://infra-s3:9000/produto/public/attachments/…` |
| Spaces | `https://produto.nyc3.digitaloceanspaces.com/public/attachments/…` |
| AWS | `https://produto.s3.amazonaws.com/public/attachments/…` |
| `STORAGE_PUBLIC_URL=https://arquivos.produto.com.br` | `https://arquivos.produto.com.br/public/attachments/…` |

---

## 3. Regras

- 🔴 **Provedor é dado, nunca classe nem `if`.** Diferença entre provedores entra como chave de `config/storage.php`.
  Driver novo só para protocolo que não é S3 (`AppServiceProvider::resolveBucketAdapter()`).
- 🔴 **Injete o `BucketInterface`.** Nunca instancie o `S3CompatibleBucket` num controller ou service de domínio, e
  nunca `env()` fora de `config/`: com `config:cache` ele devolve null em silêncio.
- 🔴 **Depois de mexer em `STORAGE_*`, `php artisan storage:check`.** No Coolify, env só entra com **Redeploy**
  (Restart mantém o env antigo); o comando roda no terminal do Resource. Web, worker e scheduler precisam das mesmas
  chaves: o worker e o scheduler limpam órfãos e eliminam a conta.
- 🔴 **O bucket não é criado no upload.** Ambiente novo de DEV: `storage:check --create`. Em produção o `--create` se
  recusa: bucket se cria no painel do provedor.
- 🔴 **Credencial própria.** `STORAGE_KEY`/`STORAGE_SECRET` não são a `AWS_*` de outro serviço. No Spelt, limpar a
  credencial de um provedor derrubou o upload que usava a mesma chave.
- 🔴 **Público só sob `public/`, e só imagem.** O privado nunca recebe URL do bucket na resposta da API.
- ⚠️ **`STORAGE_PUBLIC_URL` muda a URL dos uploads novos, não a dos antigos.** O que já está no banco continua com o
  host de quando foi gravado. Trocar de provedor com arquivo público gravado pede um domínio próprio na frente do
  bucket desde o primeiro dia, ou a reescrita das URLs.
- ⚠️ **`STORAGE_ENDPOINT` sem o bucket no host.** O SDK prepende o bucket: `produto.produto.nyc3…` falha de
  certificado. O `storage:check` recusa antes de chamar o provedor.

### O que o `storage:check` prova

| Passo | O que acusa quando falha |
|---|---|
| Envio privado, Leitura, URL pré-assinada | Credencial, bucket, endpoint ou região errados. `SignatureDoesNotMatch`, `InvalidAccessKeyId`, `NoSuchBucket` e `AccessControlListNotSupported` saem traduzidos para a env que os causa |
| Objeto privado recusado sem assinatura | Bucket inteiro público: o arquivo de um cliente abriria para quem tivesse o link |
| Envio público aberto pela URL gravada | Provedor que não aceita ACL, policy ausente em `public/*`, ou `STORAGE_PUBLIC_URL` apontando para outro lugar |
| Listagem, Exclusão | Chave sem permissão de listar ou apagar: a limpeza de órfãos e a eliminação da conta falhariam em silêncio |

Nunca imprime credencial: só diz se está definida. A sonda usa `private/_storage-check/` e `public/_storage-check/`
e apaga o que criou.

---

## 4. Anexos

O passo a passo de uso (a entrada no catálogo, as rotas, as decisões já tomadas) está no `CLAUDE.md` da API, seção
"Anexos". Aqui fica o que atravessa as duas camadas.

- **Chave do objeto:** `{private|public}/attachments/{conta}/{uso}/{dono}/{id}.{ext}`. A raiz `attachments/` é do
  módulo. O que o produto gravar no bucket por conta própria (mídia gerada, arquivo de importação) usa outra raiz,
  porque o `attachment:purge` apaga, dentro desta, todo objeto sem linha.
- **Tabela:** `file_attachments`. O dono é `attachable_type`/`attachable_id` em texto, sem FK.
- **Limpeza:** `attachment:purge`, diário às 03:30. `--dry-run` mostra o que sairia.
- **Eliminação da conta:** as linhas saem no plano do `AccountPurgeService`; os objetos, depois do commit, pelos
  prefixos `private/attachments/{conta}/` e `public/attachments/{conta}/`.
- **Limite de tamanho real:** o menor entre o `max_kilobytes` do uso, o `upload_max_filesize`/`post_max_size` do PHP
  e o `client_max_body_size` do nginx. O envio lê o arquivo inteiro na memória.

---

## 5. Trocar de provedor

1. Criar o bucket no provedor novo (seção 2) e copiar os objetos mantendo as chaves (`rclone sync`).
2. Trocar os valores de `STORAGE_*` nos Resources do produto, Redeploy, `php artisan storage:check`.
3. ⚠️ As URLs públicas já gravadas apontam para o provedor antigo. Com `STORAGE_PUBLIC_URL` num domínio próprio desde
   o início, basta apontar o domínio para o bucket novo; sem ele, reescrever `file_attachments.url`.

---

## 6. Levar a um produto derivado

Para o produto que nasceu do kit antes de 2026-12-22. Tamanho P quando o produto ainda não tem upload; M quando já
tem um (migração dos arquivos existentes).

### 6.1 Trazer as peças

Do repositório do kit, a partir do commit `feat(storage)` e do `feat(file)` de 2026-12-22. São arquivos novos, mais
quatro edições em arquivo existente.

| Copiar inteiro (`code/api`) | |
|---|---|
| `config/storage.php` | |
| `app/Contracts/Storage/BucketInterface.php` · `app/Services/Storage/S3CompatibleBucket.php` · `app/Support/Storage/ObjectContentType.php` | cliente |
| `app/Console/Commands/Storage/CheckStorageCommand.php` | `storage:check` |
| `app/Models/File/Attachment.php` · `app/Services/File/*` · `app/Http/Controllers/File/*` · `routes/api/File/*` · `app/Traits/Concerns/HasAttachments.php` · `app/Events/File/*` · `app/Console/Commands/File/PurgeAttachmentsCommand.php` | Anexos |
| `database/migrations/File/2026_12_22_000001_create_file_attachments_table.php` | |
| `tests/Support/Storage/InMemoryBucket.php` · `tests/Unit/Storage/*` · `tests/Feature/Storage/*` · `tests/Feature/AttachmentTest.php` · `tests/Feature/AttachmentUploadLinkTest.php` | testes |

| Editar | O quê |
|---|---|
| `composer.json` | `composer require aws/aws-sdk-php:^3.371` no container |
| `app/Providers/AppServiceProvider.php` | o bind do `BucketInterface` e o `resolveBucketAdapter()` |
| `app/Services/Core/Account/AccountPurgeService.php` | `AttachmentService` no construtor, `file_attachments` no `plan()`, `deleteAccountFiles()` depois do commit |
| `routes/console.php` | `attachment:purge` diário |
| `phpunit.xml` | as três linhas que zeram `STORAGE_*` |
| `.env.example` | o bloco `STORAGE_*` |
| `tests/Feature/AccountPurgeTest.php` | os anexos na conta de teste (o teste de schema já cobra a tabela nova) |

Da Platform (`code/platform`):

| Copiar inteiro | Editar |
|---|---|
| `resources/views/components/shared/attachments.blade.php` · `resources/views/components/shared/_attachments_body.blade.php` · `resources/js/modules/attachments.js` | `resources/js/bootstrap.js` (o import do módulo, antes do Alpine) · `resources/js/modules/helpers.js` (`formatBytes`) · `tests/Support/AlpineContract.php` (`'shared.attachments' => ['owner']` em `EXPRESSION_PROPS`) · `tests/Feature/AlpineContractTest.php` (o módulo em `globalScripts()`) |

A tela de exemplo (`/dev/attachments`) e os usos `example_*` da API não vão para o produto que já tem tela própria.

### 6.2 Declarar os usos

Uma entrada por lugar que aceita arquivo, em `AttachmentCatalog::all()`, e o `HasAttachments` no model dono. Onde o
produto apaga o dono, `AttachmentService::deleteFor($dono)`.

### 6.3 Ambiente

| Onde | O quê |
|---|---|
| DEV | Bloco `STORAGE_*` no `.env` com o MinIO (`infra-s3`), `php artisan migrate`, `php artisan storage:check --create` |
| Produção | Bucket no provedor (seção 2). `STORAGE_*` nos três Resources (web, worker, scheduler), Redeploy, `php artisan storage:check` no terminal do web |

### 6.4 Produto que já tem upload próprio

É o caso da Fábrica de Lead (`crm_deal_files`, disco `deal_files`, envs `DEAL_FILES_*`), escrito no mesmo dia desta
entrega e ainda fora de produção.

| De | Para |
|---|---|
| Disco `deal_files` em `config/filesystems.php` e `league/flysystem-aws-s3-v3` | `config/storage.php` e `aws/aws-sdk-php` |
| `DEAL_FILES_DRIVER/KEY/SECRET/REGION/BUCKET/ENDPOINT/PATH_STYLE` | `STORAGE_*` (seção 2). O `DRIVER=local` de DEV sai: DEV usa o MinIO |
| Tabela `crm_deal_files` + `DealFile` | `file_attachments` + `Attachment`, uso `deal` no catálogo com os mesmos limites (10 por Negócio, 10 MB, as extensões de hoje) |
| `DealFileService::store/delete/orphans/deleteAccountFiles/enabled` | `AttachmentService` (as mesmas operações, com os mesmos nomes de regra) |
| `DealFileController` e as rotas de arquivo do Negócio | `/api/file/attachments?type=deal&id={negócio}`; o que o produto faz a mais (o evento no histórico do Negócio) fica num ouvinte de `AttachmentStored`/`AttachmentDeleted`, que vale para o cartão e para a API externa |
| `crm:purge-files` | `attachment:purge` |
| Cartão "Arquivos" da tela do Negócio | `<x-shared.attachments type="deal" owner="deal.id" />` |
| `CrmDealFileTest` | Os casos de máquina já estão no `AttachmentTest`; ficam os do produto (histórico, API externa) com `InMemoryBucket::fake()` |

Com arquivo já em produção, a ordem muda: criar `file_attachments`, copiar as linhas mantendo o `path` antigo como
está (a chave não precisa mudar de formato para o download funcionar) e só então apagar a tabela antiga. Arquivo com
chave fora de `attachments/` não é visto pela limpeza de órfãos nem pela eliminação da conta por prefixo: mova os
objetos para a raiz do módulo, ou mantenha a limpeza antiga até movê-los.

---

## 7. Testes

- `tests/Unit/Storage/S3CompatibleBucketTest.php`: URL gravada por provedor, ACL mandada ou omitida, listagem
  paginada, env → config, driver → cliente (`Aws\MockHandler`, sem rede).
- `tests/Feature/Storage/CheckStorageTest.php`: o `storage:check`, inclusive o bucket inteiro público.
- `tests/Feature/AttachmentTest.php`: o módulo de Anexos com usos de mentira.
- `tests/Feature/AttachmentUploadLinkTest.php`: o envio por endereço de uso único (agente pelo MCP).
- Teste do produto: `InMemoryBucket::fake()` no `beforeEach`; nenhum teste fala com bucket de verdade (o
  `phpunit.xml` zera `STORAGE_*`).

---

## Replicação e checklist de auditoria

- [ ] `php artisan storage:check` passa no ambiente, com "Objeto privado recusado sem assinatura" em `OK`
- [ ] `STORAGE_ENDPOINT` sem o bucket no host; `STORAGE_ACL=false` na AWS
- [ ] Web, worker e scheduler com as mesmas `STORAGE_*`
- [ ] `grep -rn "new S3CompatibleBucket" app` só encontra `AppServiceProvider`
- [ ] `grep -rnE "env\(['\"]STORAGE_" app routes` não encontra nada
- [ ] Todo uso público do `AttachmentCatalog` só com extensão de imagem (o catálogo lança se não for)
- [ ] Nenhuma resposta da API devolve URL do bucket para arquivo privado
- [ ] Objeto que o produto grava por conta própria fica fora da raiz `attachments/`
