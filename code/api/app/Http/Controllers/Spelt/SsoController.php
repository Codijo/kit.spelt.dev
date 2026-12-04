<?php

namespace App\Http\Controllers\Spelt;

use App\Exceptions\Spelt\SpeltUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Core\Account\Account;
use App\Services\Core\Account\AccountService;
use App\Services\Spelt\SpeltClient;
use App\Services\Spelt\SubscriptionSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Troca de token SSO → sessão local. O Platform recebe `/auth/spelt?spelt_token=...`
 * (do portal Customer do Spelt) e chama este endpoint; a API valida o token no Spelt,
 * resolve conta+usuário e devolve um token Sanctum do produto. Ver spec §8.1.
 *
 * O usuário é o membro que entrou (`user` do payload), com o papel dele no Spelt. Membro inativo não entra.
 *
 * Sessão de suporte do Spelt ("Entrar como cliente", bloco `impersonation`): o kit não abre a sessão, só registra a
 * que o Spelt abre. Entra como o membro representado, com o papel dele; o token guarda quem do Seller está ali, o
 * registro de acesso grava essa pessoa, e o `last_login_at` do membro não muda, porque não foi ele quem entrou.
 */
class SsoController extends Controller
{
    public function __construct(
        private readonly SpeltClient $spelt,
        private readonly AccountService $accounts,
        private readonly SubscriptionSync $subscriptions,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $token = $request->input('token') ?? $request->input('spelt_token');

        if (! $token) {
            return $this->fail('Token SSO ausente.', 422);
        }

        try {
            $customer = $this->spelt->validateSso($token);
        } catch (SpeltUnavailableException) {
            // Não é token inválido: o Spelt não respondeu ou recusou a chave do produto. O detalhe já está no log.
            return $this->fail('Não foi possível validar seu acesso agora. Tente de novo em instantes.', 503);
        }

        if (! $customer) {
            return $this->fail('Token SSO inválido ou expirado.', 401);
        }

        $member = $customer['user'] ?? null;

        // Membro de outro customer no payload: recusa antes de criar conta ou usuário.
        if (is_array($member) && ($member['customer_id'] ?? $customer['tenant_id']) !== $customer['tenant_id']) {
            return $this->fail('Token SSO inválido ou expirado.', 401);
        }

        [$account, $user] = $this->accounts->upsertFromSso($customer);

        if (! $user->isActive()) {
            return $this->fail('Seu acesso a esta conta está inativo. Fale com o administrador da conta no portal.', 403);
        }

        // Baseline da assinatura a partir do payload (webhooks refinam depois).
        $this->syncSubscription($account, $customer['subscriptions'] ?? []);

        $impersonation = is_array($customer['impersonation'] ?? null) ? $customer['impersonation'] : null;

        if (! $impersonation) {
            $user->forceFill(['last_login_at' => now()])->save();
        }

        $token = $user->createToken($impersonation ? 'spelt-support' : 'spelt-sso');

        if ($impersonation) {
            $token->accessToken->forceFill([
                'impersonator_spelt_user_id' => $impersonation['seller_user_id'] ?? null,
                'impersonator_name' => $impersonation['seller_user_name'] ?? null,
                'impersonator_email' => $impersonation['seller_user_email'] ?? null,
            ])->save();
        }

        return $this->ok([
            'token' => $token->plainTextToken,
            'user' => $user->only(['id', 'name', 'email', 'avatar_url']) + ['role' => $user->role?->value, 'is_admin' => $user->isAdmin()],
            'account' => $account->only(['id', 'name', 'status']),
            'has_access' => $account->fresh('subscription')->hasAccess(),
            'impersonation' => $impersonation,
        ], 201);
    }

    /** Baseline da assinatura no login: a mesma escolha do reconcile e da fatura paga (SubscriptionSync::pick). */
    private function syncSubscription(Account $account, array $subscriptions): void
    {
        if ($chosen = SubscriptionSync::pick($subscriptions)) {
            $this->subscriptions->apply($account, $chosen);
        }
    }
}
