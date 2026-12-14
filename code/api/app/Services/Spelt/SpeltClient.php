<?php

namespace App\Services\Spelt;

use App\Exceptions\Spelt\SpeltUnavailableException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente da External API v1 do Spelt (server-to-server). O produto é CLIENTE do
 * Spelt: lê plano/assinatura, consome e lê o saldo de crédito (Partner API) e gera o SSO
 * reverso. Ver spec §8.4.
 *
 * Falhas retornam null (o chamador decide o fallback) e são logadas.
 */
class SpeltClient
{
    /** Último erro capturado (status + corpo) — exposto via lastError() para comandos. */
    protected ?array $lastError = null;

    /** Detalha um plano (com features) — usado para o snapshot de entitlements. */
    public function getPlan(string $planId): ?array
    {
        return $this->get("plan/{$planId}");
    }

    /** Detalha uma assinatura — usado pelo reconcile. */
    public function getSubscription(int|string $id): ?array
    {
        return $this->get("subscription/{$id}");
    }

    /**
     * Lista as assinaturas de um customer — a FONTE DA VERDADE do reconcile (status +
     * has_access autoritativos). Devolve a lista (não o paginador).
     */
    public function getCustomerSubscriptions(string $customerId): ?array
    {
        $result = $this->get("customer/{$customerId}/subscription");

        if ($result === null) {
            return null;
        }

        return $result['data'] ?? $result; // aceita paginador {data:[...]} ou lista direta
    }

    /**
     * Membros da conta do customer, com papel efetivo e situação (o `CustomerUserDTO`) — a fonte do
     * spelt:members:reconcile. Junta as páginas; `null` se alguma falhar (o reconcile não desativa ninguém às cegas).
     */
    public function getCustomerUsers(string $customerId): ?array
    {
        $members = [];
        $page = 1;

        do {
            $result = $this->get("customer/{$customerId}/user", ['per_page' => 100, 'page' => $page]);

            if ($result === null) {
                return null;
            }

            array_push($members, ...($result['data'] ?? []));
            $last = (int) ($result['last_page'] ?? 1);
        } while ($page++ < $last);

        return $members;
    }

    /** Lotes de crédito ATIVOS de um customer — usado pelo reconcile para curar grant perdido. */
    public function getCustomerCredits(string $customerId): ?array
    {
        $result = $this->get('credit', ['customer_id' => $customerId, 'status' => 'active', 'per_page' => 100]);

        if ($result === null) {
            return null;
        }

        return $result['data'] ?? $result;
    }

    /**
     * Reporta medição para cobrança por uso (usage-based, opt-in).
     *
     * NÃO é consumo de crédito: o `usage-record` não abate lote nenhum. Crédito é consumeCredit().
     */
    public function reportUsage(array $payload): ?array
    {
        return $this->post('usage-record', $payload);
    }

    /**
     * Saldo de um tipo de crédito do customer (Partner API).
     *
     * Devolve `net_available` (pode ser negativo: o consumo além do saldo vira dívida no Spelt),
     * `total_available`, `total_debt` e `batches` (lotes ativos com validade). Timeout curto: a
     * leitura está no caminho de telas e do motor, e quem chama tem o ledger local como reserva.
     */
    public function creditBalance(string $customerId, string $slug): ?array
    {
        $path = "customer/{$customerId}/credit/{$slug}/balance";

        try {
            $response = $this->http()->timeout(5)->get($this->partnerUrl($path));
        } catch (\Throwable $e) {
            return $this->unreachable('GET', $path, $e);
        }

        return $this->unwrap($response, 'GET', $path);
    }

    /**
     * Consome créditos do customer (Partner API). O Spelt abate os lotes do mais antigo para o
     * mais novo e, sem saldo, registra o restante como dívida em vez de recusar.
     *
     * Idempotente por `reference`: repetir a mesma referência devolve o resultado da primeira
     * chamada sem debitar de novo. É isso que torna seguro o retry depois de um timeout.
     */
    public function consumeCredit(string $customerId, string $slug, int $quantity, string $reference, ?string $description = null): ?array
    {
        $path = "customer/{$customerId}/credit/{$slug}/consume";

        try {
            $response = $this->http()->post($this->partnerUrl($path), array_filter([
                'quantity' => $quantity,
                'reference' => $reference,
                'description' => $description,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            return $this->unreachable('POST', $path, $e);
        }

        return $this->unwrap($response, 'POST', $path);
    }

    /**
     * Concede um lote de créditos ao customer (External API, `credit/grant`). O Spelt emite o `credit.granted` de
     * sempre, e o lote chega ao ledger pelo webhook. Usado na devolução de crédito (CreditRefundService).
     *
     * Idempotente pelo header `Idempotency-Key` (o Spelt guarda a resposta por 24 h): o retry depois de um timeout
     * devolve o mesmo lote em vez de criar outro. `expiry_days` é obrigatório e ≥ 1.
     */
    public function grantCredit(string $customerId, string $creditTypeId, int $quantity, int $expiryDays, string $idempotencyKey, array $metadata = []): ?array
    {
        $path = 'credit/grant';

        try {
            $response = $this->http()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($this->externalUrl($path), array_filter([
                    'customer_id' => $customerId,
                    'credit_type_id' => $creditTypeId,
                    'quantity' => $quantity,
                    'expiry_days' => $expiryDays,
                    'metadata' => $metadata ?: null,
                ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            return $this->unreachable('POST', $path, $e);
        }

        return $this->unwrap($response, 'POST', $path);
    }

    /**
     * Reporta a utilização das features de capacidade da assinatura.
     *
     * É o que permite o Spelt bloquear um downgrade que violaria o uso atual (spec §10):
     * o portal Customer compara este snapshot com os limites do plano-alvo e recusa a
     * descida. O mapa SUBSTITUI o snapshot inteiro — mande todas as features de uma vez,
     * não incrementos.
     *
     * @param  array<string,int>  $usage  {"plan-feature-company": 3, "plan-feature-user": 5}
     */
    public function reportFeatureUsage(int|string $subscriptionId, array $usage): ?array
    {
        return $this->put("subscription/{$subscriptionId}/feature-usage", ['feature_usage' => $usage]);
    }

    /** Gera token de SSO reverso (produto → portal Customer do Spelt). */
    public function generateReverseSso(string $customerId): ?array
    {
        return $this->post("customer/{$customerId}/auth-token", []);
    }

    /**
     * Dispara uma notificação do produto ao cliente (e-mail e sino, pelo Spelt).
     *
     * A `Idempotency-Key` identifica o FATO, não a tentativa: no Spelt ela não expira, e a mesma
     * chave devolve o mesmo disparo para sempre. Por isso vem de quem chama; uma chave aleatória
     * por tentativa faria de cada retry um segundo e-mail ao cliente. `200` com
     * `Idempotency-Replayed` é sucesso: é o disparo anterior, retomado se estava incompleto.
     *
     * Na falha devolve null, e o lastError() traz, além de `status` e `body`, o `code` do corpo
     * (`notification_inactive`, `customer_not_found`…) e o `retry_after` do header, em segundos.
     * Sem os dois, quem repete não separa "o aviso foi desligado no Spelt" de "o Spelt está fora
     * do ar". 2xx sem o disparo no corpo (borda, proxy) é falha com `code` INVALID_RESPONSE.
     *
     * Sem `retry()` aqui: quem repete é o job (ProductNotifier), que sabe que resposta 4xx de
     * validação não se repete. Contrato: docs/technical/spelt-product-notifications.md.
     *
     * @param  array<string, scalar|null>  $data  só as chaves declaradas na notificação, no App do Spelt
     * @param  list<string>|null  $channels  subconjunto de `email` e `in_app`; null = os canais ativos
     * @return array{id: string, channels?: list<array<string, mixed>>}|null
     */
    public function sendNotification(string $event, string $customerId, array $data, string $idempotencyKey, ?array $channels = null): ?array
    {
        $path = 'notification';

        $body = array_filter([
            'event' => $event,
            'customer_id' => $customerId,
            'data' => $data,
            'channels' => $channels,
        ], fn ($value) => $value !== null && $value !== []);

        try {
            $response = $this->http()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($this->externalUrl($path), $body);
        } catch (\Throwable $e) {
            return $this->unreachable('POST', $path, $e);
        }

        $sent = $this->unwrap($response, 'POST', $path);

        if ($response->successful()) {
            if (is_array($sent) && filled($sent['id'] ?? null)) {
                return $sent;
            }

            $this->lastError = [
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
                'code' => self::INVALID_RESPONSE,
                'retry_after' => null,
            ];

            Log::warning('[Spelt] Resposta 2xx sem o disparo no corpo', ['path' => $path, 'status' => $response->status()]);

            return null;
        }

        $code = $response->json('code');

        $this->lastError = ($this->lastError ?? []) + [
            'code' => is_string($code) ? $code : null,
            'retry_after' => $this->retryAfterOf($response),
        ];

        return null;
    }

    /** `code` do lastError() quando o Spelt responde 2xx sem o corpo esperado: erro de protocolo, que se repete. */
    public const INVALID_RESPONSE = 'invalid_response';

    /** `Retry-After` em segundos; o header pode vir como número ou como data HTTP. */
    protected function retryAfterOf($response): ?int
    {
        $header = trim((string) $response->header('Retry-After'));

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $until = strtotime($header);

        return $until === false ? null : max(0, $until - time());
    }

    // ── Operações de provisionamento (usadas por dev:spelt-purchase e provisioning real) ──

    /** Lista os planos do Seller (retorna a lista, não o paginador). */
    public function listPlans(): ?array
    {
        $paginator = $this->get('plan');

        return $paginator === null ? null : ($paginator['data'] ?? []);
    }

    /** Cria um customer (Tenant) sob o Seller. Ver External v1 POST /customer. */
    public function createCustomer(array $data): ?array
    {
        return $this->post('customer', $data);
    }

    /** Cria um usuário de login para o customer (para acessar o portal Customer). */
    public function createCustomerUser(string $customerId, array $data): ?array
    {
        return $this->post("customer/{$customerId}/user", $data);
    }

    /** Cria uma assinatura (opcionalmente com fatura). Ver External v1 POST /subscription. */
    public function createSubscription(array $data): ?array
    {
        return $this->post('subscription', $data);
    }

    /** Detalha uma fatura (para ler o total antes de quitar). */
    public function getInvoice(int|string $id): ?array
    {
        return $this->get("invoice/{$id}");
    }

    /**
     * Quita uma fatura sem dinheiro real (Payment COMPLETED via applyDiscount no Spelt).
     * Com amount = total, dispara syncStatus → activateLinkedEntities (ativa + concede créditos).
     */
    /**
     * Quita a fatura pelo saldo restante.
     *
     * O Spelt deixou de aceitar `amount` neste endpoint em 2026-09-01 — a fatura é sempre
     * quitada pelo saldo restante, e desconto/ajuste parcial passou a ser
     * `POST /invoice/{id}/discount`. Enviar `amount` aqui devolve 400.
     */
    public function payInvoice(int|string $id, ?string $paymentMethodType = null, ?string $reason = null): ?array
    {
        return $this->post("invoice/{$id}/pay", array_filter([
            'payment_method_type' => $paymentMethodType,
            'reason' => $reason,
        ]));
    }

    // ── Catálogo (usadas por spelt:catalog:sync) ──

    /**
     * Lista TODOS os itens de um recurso paginado do catálogo (`plan`, `plan-feature`,
     * `plan-category`, `credit-type`). Percorre as páginas: ler só a primeira (20 por padrão)
     * faria o sync não achar um slug existente e criar duplicata.
     */
    public function listCatalog(string $resource, array $query = []): ?array
    {
        $items = [];
        $page = 1;

        do {
            $paginator = $this->get($resource, $query + ['per_page' => 100, 'page' => $page]);
            if ($paginator === null) {
                return null;
            }

            array_push($items, ...($paginator['data'] ?? []));
        } while ($page++ < (int) ($paginator['last_page'] ?? 1));

        return $items;
    }

    public function createCatalogItem(string $resource, array $data): ?array
    {
        return $this->post($resource, $data);
    }

    /** Atualização parcial: só os campos enviados mudam. */
    public function updateCatalogItem(string $resource, string $id, array $data): ?array
    {
        return $this->put("{$resource}/{$id}", $data);
    }

    /** Vínculos plano↔feature, com o `custom_value` cru do pivot. */
    public function listPlanFeatures(string $planId): ?array
    {
        return $this->get("plan/{$planId}/feature");
    }

    /** Upsert do vínculo — o Spelt notifica os assinantes a cada chamada, então só chame se mudou. */
    public function linkPlanFeature(string $planId, string $featureId, string $value): ?array
    {
        return $this->post("plan/{$planId}/feature", [
            'plan_feature_id' => $featureId,
            'custom_value' => $value,
            'status' => 'active',
        ]);
    }

    public function listPlanCreditGrants(string $planId): ?array
    {
        return $this->get("plan/{$planId}/credit-grant");
    }

    /**
     * Upsert por `credit_type_id`. ⚠️ `expiry_days` e `status` omitidos voltam ao padrão do Spelt
     * (0 e active) — reenvie os valores atuais para não apagar o que foi ajustado na tela.
     */
    public function upsertPlanCreditGrant(string $planId, array $data): ?array
    {
        return $this->post("plan/{$planId}/credit-grant", $data);
    }

    /** Último erro da External API (status + corpo) para depuração em comandos. */
    public function lastError(): ?array
    {
        return $this->lastError;
    }

    /**
     * Valida (e consome) um token de SSO com a API Key do produto. Retorna os dados do customer, ou null.
     *
     * Usa `GET /seller/external/v1/sso/validate`, que só entrega token emitido pela conta da chave. A rota pública
     * (`/public/sso/validate`, sem chave) aceitava token gerado pela Loja de QUALQUER Seller do Spelt: alguém criava a
     * própria Loja, gerava um token e o entregava ao produto, que abria conta e espelhava as assinaturas do payload
     * (incidente de 2026-11-18 no Spelt). Token de outra conta volta 404, como token vencido.
     *
     * Só o 404 quer dizer "token inválido". Qualquer outra falha (chave recusada, 5xx, rede) lança
     * SpeltUnavailableException: tratada como null, uma `SPELT_API_KEY` errada derrubava todo login com a
     * mensagem de token vencido e nenhuma linha no log (achado na iPORTO, 2026-11-18).
     *
     * @throws SpeltUnavailableException
     */
    public function validateSso(string $token): ?array
    {
        try {
            $response = $this->http()->get($this->externalUrl('sso/validate'), ['token' => $token]);
        } catch (\Throwable $e) {
            $this->unreachable('GET', 'sso/validate', $e);

            throw new SpeltUnavailableException('Spelt inacessível na validação do SSO.', previous: $e);
        }

        if ($response->status() === 404) {
            return null;
        }

        $data = $this->unwrap($response, 'GET', 'sso/validate');

        if (! is_array($data)) {
            throw new SpeltUnavailableException("Spelt respondeu {$response->status()} na validação do SSO.");
        }

        return $data;
    }

    protected function get(string $path, array $query = []): ?array
    {
        // Query vazia não vai como argumento: o cliente HTTP trocaria por ela a query string que
        // estiver escrita no caminho, e o filtro sumiria sem erro.
        $response = $query === []
            ? $this->http()->get($this->externalUrl($path))
            : $this->http()->get($this->externalUrl($path), $query);

        return $this->unwrap($response, 'GET', $path);
    }

    protected function post(string $path, array $body): ?array
    {
        $response = $this->http()->post($this->externalUrl($path), $body);

        return $this->unwrap($response, 'POST', $path);
    }

    protected function put(string $path, array $body): ?array
    {
        $response = $this->http()->put($this->externalUrl($path), $body);

        return $this->unwrap($response, 'PUT', $path);
    }

    protected function unwrap($response, string $method, string $path): ?array
    {
        if ($response->successful()) {
            $this->lastError = null;

            return $response->json('data');
        }

        $this->lastError = ['status' => $response->status(), 'body' => $response->json() ?? $response->body()];

        Log::warning('[Spelt] External API falhou', [
            'method' => $method, 'path' => $path, 'status' => $response->status(),
        ]);

        return null;
    }

    /** Falha de rede (timeout, DNS, conexão recusada): mesmo contrato do unwrap — null + lastError. */
    protected function unreachable(string $method, string $path, \Throwable $e): null
    {
        $this->lastError = ['status' => null, 'body' => $e->getMessage()];

        Log::warning('[Spelt] API inacessível', ['method' => $method, 'path' => $path, 'error' => $e->getMessage()]);

        return null;
    }

    protected function http(): PendingRequest
    {
        return Http::acceptJson()
            ->withToken((string) config('services.spelt.api_key'))
            ->timeout(10);
    }

    protected function externalUrl(string $path): string
    {
        return $this->url('/api/seller/external/v1/'.ltrim($path, '/'));
    }

    /** Partner API: as rotas de crédito por customer (saldo e consumo), com a mesma API Key. */
    protected function partnerUrl(string $path): string
    {
        return $this->url('/api/partner/v1/'.ltrim($path, '/'));
    }

    protected function url(string $path): string
    {
        return rtrim((string) config('services.spelt.url'), '/').$path;
    }
}
