# Notificações do produto pelo Spelt

> **Data:** 2026-12-04 · **Escopo:** `code/api` · **Origem:** padrão entregue na iPORTO em 2026-12-02 (`3b65cd37`)
> **Para quem:** quem vai fazer o produto avisar o cliente (e-mail e sino do portal) a partir de um fato do produto.
> A Referência pública da rota fica em docs.spelt.com.br (Referência → Notificações).

---

## 1. O que fica de cada lado

O Spelt entrega avisos ao cliente em nome do Seller. O produto **detecta o fato e chama uma rota**; o Spelt cuida do
resto.

| Produto | Spelt |
|---|---|
| Detectar o fato (limite do plano atingido, importação concluída…) | Texto de cada canal, escrito no App do Spelt, sem deploy |
| Montar os dados do fato (`data`) | Remetente, descadastro, preferências do cliente |
| Chamar `POST /notification` uma vez por fato, com chave de idempotência | E-mail para a conta do cliente e aviso no sino do portal, com registro de cada entrega |
| Tratar a resposta (seguir, tentar de novo ou desistir) | Recusar o que não pode sair, com motivo |

Não há template, remetente nem descadastro no produto.

## 2. Preparação no Spelt (uma vez por aviso, no App)

Em **Comunicação → Notificações do produto**:

| Campo | O que pôr | Observação |
|---|---|---|
| **Chave** | O valor do `case` em `ProductNotificationEvent` | Minúsculas, números, e `.`, `_` ou `-` entre eles. **Não muda depois de criada** |
| **Tipo** | Transacional ou Marketing | Marketing exige o link `[unsubscribe_url]` no e-mail e gateway de e-mail próprio, e não chega a quem se descadastrou |
| **Dados do seu sistema** | Uma linha por valor que o produto manda em `data` | Nome (vira `[data.nome]` no texto), rótulo, tipo (texto ou link) e exemplo |
| **Texto** | E-mail e/ou aviso no painel | |

O Spelt trata `data` como texto: número vai formatado pelo produto ("1.000", "6,2").

## 3. Contrato

Base: `SPELT_API_URL`. Credencial: a `SPELT_API_KEY`. Se a chave tiver papel, ele precisa alcançar **Comunicação**
com escrita.

### 3.1 `POST /api/seller/external/v1/notification`

```http
POST /api/seller/external/v1/notification
Authorization: Bearer splt_live_…
Idempotency-Key: usage.limit_reached:01HZ3V8Q6N2C9K4T7R1M5B0XYA:contacts:2026-12
Content-Type: application/json
Accept: application/json

{
  "event": "usage.limit_reached",
  "customer_id": "01HZ3V8Q6N2C9K4T7R1M5B0XYA",
  "data": { "feature": "Contatos", "limit": "1.000" }
}
```

| Campo | Obrigatório | Regra |
|---|---|---|
| `Idempotency-Key` (header) | **sim** | Até 255 caracteres. Mesma chave na mesma conta = mesmo disparo, **para sempre** (não expira) |
| `event` | sim | A chave da notificação criada no App |
| `customer_id` | sim | `core_accounts.spelt_tenant_id`. Cliente de outra conta = 404 |
| `user_id` | não | Um usuário do cliente no Spelt, para só ele receber. Sem ele: e-mail da conta + sino de todos os usuários |
| `data` | não | Objeto plano, valores simples, até 8 KB. **Só as chaves declaradas no App entram**. Dado do tipo link precisa começar com `https://` |
| `channels` | não | Subconjunto de `["email", "in_app"]`. Sem ele, todos os canais ativos na notificação |

**Respostas e o que o kit faz com cada uma** (`ProductNotifier::deliver()`):

| Status | Corpo | O que acontece |
|---|---|---|
| `201` | o disparo | Grava o `data.id` e os canais; `accepted`. Canal `failed` / `enqueue_failed`: nova tentativa com a mesma chave |
| `200` + `Idempotency-Replayed: true` | o disparo anterior | Sucesso. Disparo incompleto é retomado pelo Spelt nesta chamada, sem duplicar o que já saiu |
| `400 notification_inactive`, `no_active_channel`, `own_email_gateway_required` | `{message, code}` | **Não repete.** `refused`, com o `code` |
| `401` / `403` (`key_role_denied`, `key_read_only`) | `{message}` / `{message, code}` | **Não repete.** Problema de credencial |
| `404 notification_not_found`, `customer_not_found` | `{message, code}` | **Não repete.** Chave do aviso errada ou vínculo desatualizado |
| `422` | `{message, errors}` | **Não repete.** Erro de montagem do pedido: corrigir o código. O `errors` vai para o `last_error` |
| `429` | `{message}` + `Retry-After` | Repete depois do `Retry-After` |
| `5xx`, timeout, rede, 2xx sem o disparo no corpo | — | Repete com a **mesma** `Idempotency-Key` |

Corpo do disparo (`201`, `200` e `GET /notification/{id}`):

```json
{
  "data": {
    "object": "notification",
    "id": "01KBW3J8Y5N6M2Q4R7T9V1X3ZA",
    "event": "usage.limit_reached",
    "customer_id": "01HZ3V8Q6N2C9K4T7R1M5B0XYA",
    "livemode": true,
    "channels": [
      { "channel": "email", "status": "queued", "reason": null, "deliveries": [] },
      { "channel": "in_app", "status": "skipped", "reason": "no_users", "deliveries": [] }
    ],
    "preview": null
  }
}
```

Estado do canal: `queued`, `sent`, `failed` (com `reason: enqueue_failed` quando nem entrou na fila), `partial`,
`skipped` (com `reason`: `channel_disabled`, `no_email`, `unsubscribed`, `no_users`, `preference_disabled`) e
`simulated` (chave de teste). **Canal pulado não é erro**: o `201` vem do mesmo jeito, e não se repete.

### 3.2 Chave de teste

Com `splt_test_…`, o Spelt **não entrega nada**: grava o disparo com `livemode: false` e devolve em `preview` o assunto
e o corpo de cada canal já renderizados. É como se homologa a montagem de `data` em DEV. A chave de idempotência da
homologação não gasta a de produção.

## 4. Como está no kit

| Peça | Papel |
|---|---|
| `Enums\Type\Spelt\ProductNotificationEvent` | **Ponto de extensão.** Um `case` por aviso; o valor é a chave no App do Spelt. Vem com um exemplo (`usage.limit_reached`) |
| `Services\Spelt\ProductNotifier` | `notify()` grava o fato e enfileira; `deliver()` conduz o disparo; `keyFor()` monta a chave do fato |
| `Models\Spelt\ProductNotification` (`spelt_product_notifications`) | Uma linha por fato, única pela `idempotency_key`, com o estado do disparo (`ProductNotificationStatus`) |
| `Jobs\Spelt\ProductNotificationJob` | 6 tentativas, espera de 1, 5, 15, 30 e 60 min (ou o `Retry-After`, se maior; teto de 1 dia) |
| `SpeltClient::sendNotification()` | Devolve o disparo, ou null com `code` e `retry_after` no `lastError()`. Não repete por dentro |

### 4.1 Criar um aviso

1. Crie a notificação no App do Spelt (seção 2) e declare os dados.
2. Acrescente o `case` em `ProductNotificationEvent`, com o mesmo valor da chave.
3. Onde o produto detecta o fato:

```php
$notifier->notify(
    $account,
    ProductNotificationEvent::USAGE_LIMIT_REACHED,
    ProductNotifier::keyFor(ProductNotificationEvent::USAGE_LIMIT_REACHED, $account, 'contacts', '2026-12'),
    data: ['feature' => 'Contatos', 'limit' => '1.000'],
    context: ['current' => 1000],   // fica só no produto, para diagnóstico e contagem
);
```

`notify()` não estoura em quem detecta e não espera o Spelt: falha ao gravar ou enfileirar vai para o log e devolve
null.

### 4.2 A chave de idempotência é do fato

A chave não expira no Spelt, então ela precisa identificar **o fato**, não a tentativa. `keyFor()` monta
`{evento}:{spelt_tenant_id}:{partes}`; as partes são o que torna o fato único:

| Fato | Partes | Efeito |
|---|---|---|
| Limite de uma feature atingido no ciclo | feature, `AAAA-MM` | Uma vez por feature e por mês |
| Recurso específico (importação concluída) | id do recurso | Uma vez por recurso |
| Limite cruzado (taxa acima do teto) | id do recurso, `AAAA-MM-DD` do cruzamento | Voltar abaixo e subir de novo em outro dia é outro fato |
| Aviso único na vida da conta | nenhuma | Uma vez por cliente |

Gerar a chave com `uniqid()`, com o id do job ou com a hora da tentativa anula a proteção: a nova tentativa vira um
segundo e-mail.

### 4.3 Flag e fila

- `SPELT_NOTIFICATIONS_ENABLED` (padrão `false`): lida só no job, no worker. Desligada, o fato é gravado e a linha fica
  `disabled`; o aviso não sai, nem depois de ligar. Em DEV, ligue só com chave `splt_test_`: o banco costuma ser cópia
  de produção, e um fato detectado lá avisaria o cliente real.
- `QUEUE_SPELT_NOTIFICATION` (padrão `default`): já está em `config/horizon.php`.

### 4.4 O que fica gravado

| `status` | Quer dizer |
|---|---|
| `pending` | Fato gravado; disparo em andamento ou aguardando nova tentativa |
| `accepted` | O Spelt aceitou. Não quer dizer que o e-mail chegou: o que cada canal fez está em `channels` |
| `refused` | Recusa definitiva, com o `refusal_code`. Sai em `Log::error`, porque pede gente |
| `failed` | Esgotou as tentativas. `last_error` traz a causa da última |
| `disabled` | A emissão estava desligada quando o job rodou |

Linha `pending` sem nenhuma tentativa há mais de 60 minutos perdeu o job (o `dispatch` falhou depois do INSERT): a
detecção seguinte do mesmo fato a reenfileira.

As linhas saem na eliminação de dados da conta (`AccountPurgeService`). A chave continua valendo no Spelt: o mesmo fato
detectado depois devolve o disparo antigo, sem reenviar.

## 5. Checklist de um aviso novo

- [ ] Notificação criada e ativa no App do Spelt, com os dados declarados com os mesmos nomes que o código manda.
- [ ] `case` em `ProductNotificationEvent` com a chave idêntica.
- [ ] Chave de idempotência por `keyFor()`, coberta por teste: duas detecções do mesmo fato = um disparo.
- [ ] Homologação em DEV com a chave de teste (`preview` confere os textos com os dados reais).
- [ ] `SPELT_NOTIFICATIONS_ENABLED=true` no worker de produção.

Testes do padrão: `code/api/tests/Feature/ProductNotificationTest.php`.
