# Storage S3 compatível (`S3CompatibleBucket` + `STORAGE_*`) e módulo de Anexos

> **Data:** 2026-12-22 · **Status:** blocos 1 a 4 concluídos em 2026-12-22; bloco 5 escrito, a executar na Fábrica de Lead · **Escopo:** `code/api` (`Contracts\Storage`, `Services\Storage`,
> `Services\File`, `config/storage.php`, `storage:check`, eliminação da conta), `code/platform` (componente de anexos)
> e a documentação do kit
> **Vizinhos:** `ExportCatalog` (o molde da "máquina pronta, faltam os tipos"), `AccountPurgeService`,
> `api.spelt.com.br/docs/technical/object-storage.md` (de onde o cliente vem)

## Contexto

O kit não fala com bucket. Arquivo aqui é só o da exportação, num disco local (`config/filesystems.php › exports`), que
serve porque o arquivo vence em dias. Um arquivo que o cliente envia não vence, e o disco do contêiner some a cada
deploy: precisa de bucket.

Dois fatos de 2026-12-22 pedem a peça agora:

- O Spelt unificou o storage dele num cliente só para todo provedor que fala S3 (`S3CompatibleBucket`), com uma
  família de envs (`STORAGE_*`) e um command de conferência (`storage:check`). A spec do kit promete esse contrato
  desde o início (`docs/technical/starter-kit.md`, linha "Storage") e ele nunca foi trazido.
- A Fábrica de Lead está escrevendo o envio de PDF no Negócio com disco, envs (`DEAL_FILES_*`), tabela e limpeza
  próprios. O próximo produto escreveria tudo de novo.

Decisões do Otávio em 2026-12-22:

| Tema | Decisão | O que foi recusado |
|---|---|---|
| Base técnica | Portar o cliente do Spelt: `BucketInterface` + `S3CompatibleBucket` + `config/storage.php` + `storage:check` | Disco `s3` do Laravel lido de `STORAGE_*` |
| Escopo | Storage **e** um módulo de Anexos pronto, no molde da Exportação | Só a camada de storage, cada produto com a sua tabela |
| Visibilidade | Arquivo privado e arquivo público nesta entrega | Só privado |
| Provedores | MinIO em DEV; DigitalOcean Spaces e AWS S3 homologados para produção | — |

### O que muda em relação ao cliente do Spelt

O arquivo é o do Spelt, com três diferenças, todas para a AWS e para o público funcionarem igual nos três provedores:

| Diferença | Por quê |
|---|---|
| `STORAGE_ACL` (padrão `true`); com `false` nenhuma chamada leva ACL | Bucket novo da AWS nasce com ACL desligada e recusa o envio que traz `x-amz-acl` (`AccessControlListNotSupported`). Sem ACL, o público vem de policy |
| Objeto público mora sob o prefixo `public/` | É o que permite liberar leitura por policy só do que é público, em qualquer provedor. No MinIO, que ignora ACL, o `storage:check --create` libera só `public/*`: o privado fica privado também em DEV |
| `listObjects()` no contrato | A limpeza de órfãos precisa listar o bucket. O Spelt não tem esse método |

As três voltam ao Spelt por tarefa própria (`api.spelt.com.br/docs/todo/`), para as duas cópias seguirem iguais.

## Escopo

Roteiro em blocos, na ordem de dependência.

| # | Bloco | Gate | Estado |
|---|---|---|---|
| 1 | Camada de storage na API: `aws/aws-sdk-php`, `config/storage.php`, `BucketInterface`, `S3CompatibleBucket`, `ObjectContentType`, bind, `storage:check`, `.env.example` | `S3CompatibleBucketTest` e `CheckStorageTest`; `storage:check` verde no MinIO de DEV | ✅ |
| 2 | Módulo de Anexos na API: `file_attachments`, `AttachmentCatalog`, `AttachmentService`, rotas, `attachment:purge`, eliminação da conta | `AttachmentTest`, `AccountPurgeTest`; suíte inteira verde | ✅ |
| 3 | Platform: `<x-shared.attachments>` (enviar, baixar, excluir) | 👤 teste visual numa tela de exemplo | ✅ `composer test` verde, API exercitada por HTTP em DEV e tela `/dev/attachments` aprovada pelo Otávio em 2026-12-22 |
| 4 | Documentação: `docs/technical/object-storage.md`, `CLAUDE.md` da API e da Platform, `README.md`, `starter-kit.md`, onboarding do `deploy.spelt.dev` | — | ✅ |
| 5 | Roteiro de adoção para produto derivado, com a Fábrica de Lead como primeiro caso | 👤 a Fábrica roda o roteiro | 🔄 escrito (`object-storage.md` §6 e a tarefa no repositório da Fábrica); falta executar lá |

### Bloco 1 — camada de storage

- `config/storage.php`: `driver` (só `s3`), `bucket`, `key`, `secret`, `region`, `endpoint`, `path_style`, `acl`,
  `public_url`. Sem fallback para nome antigo: o kit nunca teve outro.
- `App\Services\Storage\S3CompatibleBucket`: o do Spelt, com as três diferenças acima.
- `storage:check`: recusa configuração errada antes de chamar o provedor e faz a sonda. Em relação ao do Spelt, o
  envio público vai em `public/_storage-check/` e há um passo a mais: o objeto **privado** tem de responder recusa
  quando aberto sem assinatura. É o que acusa bucket inteiro público.
- `storage:check --create` (só fora de produção): cria o bucket e a policy de leitura de `public/*`.
- `storage:check --skip-public`: para o produto em que todo uso é privado e o bucket não tem leitura pública.
- Credencial própria: `STORAGE_KEY`/`STORAGE_SECRET`, nunca as `AWS_*` de outro serviço.

### Bloco 2 — módulo de Anexos

O produto declara **onde** aceita arquivo; o kit entrega o resto.

- `Services\File\AttachmentCatalog`: allowlist por uso (`'deal' => ['model' => Deal::class, 'visibility' => 'private',
  'max_files' => 10, 'max_kilobytes' => 10240, 'extensions' => [...]]`). Nasce vazio; `fake()`/`restore()` para teste.
- `Models\File\Attachment` (`file_attachments`): conta, autor, uso, dono (`attachable_type`/`attachable_id`, texto, sem
  FK, serve a ULID e a inteiro), nome original, chave no bucket, tamanho, tipo, checksum, `is_public`, `url`.
- `Services\File\AttachmentService`: `store()`, `delete()`, `deleteFor($dono)`, `deleteAccountFiles()`, `orphans()`.
  A chave é `{private|public}/attachments/{conta}/{uso}/{dono}/{id}.{ext}`: leva id, nunca o nome. A raiz
  `attachments/` é do módulo, e a limpeza de órfãos só olha dentro dela: o que o produto gravar no bucket por conta
  própria usa outra raiz. O objeto é gravado antes da linha e apagado depois dela; o limite por dono é conferido sob
  trava. Chaves opcionais do catálogo: `replace` (no limite, o envio novo tira o mais antigo: avatar, logo) e
  `admin_only` (só quem administra a conta envia e exclui).
- Público só para imagem de lista fechada (`png`, `jpg`, `jpeg`, `webp`, `gif`), conferida pelo conteúdo. SVG fica
  fora: o kit não tem o sanitizador do Spelt.
- Rotas (`auth:api` + `spelt.access`): `GET /file/attachments?type=&id=`, `POST /file/attachments` (multipart),
  `GET /file/attachments/{id}/download`, `DELETE /file/attachments/{id}`. O privado só sai pela API, que confere a
  conta.
- Sem bucket configurado o módulo responde `enabled: false` e recusa o envio com mensagem: a tela mostra a ação
  desabilitada com o motivo, o resto do produto sobe normalmente.
- `attachment:purge` diário: objeto sem linha (com mais de 1 h) e linha cujo dono não existe mais. Uso que saiu do
  catálogo não tem arquivo apagado: só avisa.
- `AccountPurgeService`: `file_attachments` no plano; os objetos dos dois prefixos da conta saem depois do commit.
- `Tests\Support\Storage\InMemoryBucket`: o bucket em memória que os testes do produto usam no lugar do contrato.

### Bloco 3 — Platform

`<x-shared.attachments type="deal" owner="deal.id" />` (`owner` é uma expressão Alpine que devolve o id do dono):
lista, envio com progresso pelo botão ou arrastando, download e exclusão com confirmação; limites e tipos aceitos vêm
da API (`AttachmentCatalog::forUi()`). Envio indisponível (sem bucket, sem permissão, no limite) fica desabilitado
com o motivo. O comportamento mora em `resources/js/modules/attachments.js`, global, e o cartão cria o próprio
escopo: a tela não escreve método nenhum.

Tela de exemplo, só em `local`: `/dev/attachments`, com três usos que a API traz também só em `local`
(`AttachmentCatalog::examples()`). O produto derivado apaga as duas coisas quando tiver a primeira tela de verdade.

### Bloco 5 — adoção num produto derivado

Passo a passo em `docs/technical/object-storage.md`, seção "Levar a um produto derivado": o que copiar, as envs no
Coolify por provedor, a conferência. Para a Fábrica: `crm_deal_files` → `file_attachments`, `DEAL_FILES_*` →
`STORAGE_*`, `DealFileService` → uma entrada no `AttachmentCatalog`.

## Aceite

- `php artisan test tests/Unit/Storage tests/Feature/Storage tests/Feature/AttachmentTest.php tests/Feature/AccountPurgeTest.php` verde, sem rede.
- `php artisan storage:check` verde no MinIO de DEV, com o privado recusado sem assinatura.
- Arquivo de outra conta responde 404/403, e a eliminação da conta não deixa objeto no bucket.
- Trocar de provedor (MinIO → Spaces → AWS) é mudar os valores da tabela de `docs/technical/object-storage.md`.
- Quem já usa o kit e não declara `STORAGE_*` não percebe nada: nenhuma rota existente muda.

## Limite conhecido

A AWS não foi exercitada contra um bucket real nesta entrega: os testes travam o formato da chamada por provedor
(`Aws\MockHandler`), e a conferência de verdade é o `storage:check` no bucket de quem adotar.

---
💻 blocos 1, 2, 3, 4 e 5 (escrita) · 👤 teste visual do bloco 3 e execução do bloco 5 na Fábrica · G ·
ref: `api.spelt.com.br/docs/todo/done/2026-12-22-storage-cliente-s3-compativel-unico-e-envs-storage.md`
