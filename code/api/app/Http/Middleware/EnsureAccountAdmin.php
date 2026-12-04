<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Só o Admin da conta: o que configura a conta ou muda a assinatura. Os demais papéis operam. O papel é o
 * do membro no Spelt (UserRole). Alias `account.admin`; vem depois do `auth:api`.
 *
 * O `/me` leva `user.is_admin` para o Platform desabilitar a ação antes do clique.
 */
class EnsureAccountAdmin
{
    public const MESSAGE = 'Só o administrador da conta pode fazer isto. O papel de cada pessoa é definido na tela Membros do portal.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isAdmin()) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        return $next($request);
    }
}
