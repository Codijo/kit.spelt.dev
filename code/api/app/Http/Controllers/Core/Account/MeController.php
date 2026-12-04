<?php

namespace App\Http\Controllers\Core\Account;

use App\Http\Controllers\Controller;
use App\Services\Billing\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Contexto do usuário autenticado: conta, assinatura, entitlements e saldo de créditos.
 *
 * O `credit_balance` é o número a mostrar. Quem diz se a conta pode consumir é o `can_consume`:
 * em plano com excedente (`credit_overage`) o saldo fica negativo e a conta segue consumindo.
 *
 * `user.role` é o papel do membro no Spelt e `user.is_admin` diz se ele administra a conta (middleware
 * `account.admin`). `impersonation` vem preenchido na sessão de suporte do Spelt, para a tela avisar quem está no
 * lugar do membro.
 */
class MeController extends Controller
{
    public function __invoke(Request $request, CreditService $credits): JsonResponse
    {
        $user = $request->user()->load('account.subscription');
        $account = $user->account;
        $token = $user->currentAccessToken();

        return $this->ok([
            'user' => $user->only(['id', 'name', 'email', 'avatar_url']) + ['role' => $user->role?->value, 'is_admin' => $user->isAdmin()],
            'impersonation' => $user->isImpersonated() ? [
                'name' => $token->impersonator_name,
                'email' => $token->impersonator_email,
            ] : null,
            'account' => $account?->only(['id', 'name', 'status']),
            'subscription' => $account?->subscription,
            'entitlements' => $account?->subscription?->entitlements,
            'credit_balance' => $account?->creditBalance(),
            'can_consume' => $account ? $credits->canConsume($account) : false,
            'credit_overage' => $account ? (bool) ($credits->speltBalance($account)['has_overage'] ?? false) : false,
            'has_access' => $account?->hasAccess(),
        ]);
    }
}
