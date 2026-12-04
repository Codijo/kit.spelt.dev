<?php

namespace App\Services\Core\Account;

use App\Enums\Status\Core\UserStatus;
use App\Enums\Type\Core\UserRole;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Espelha os membros da conta do cliente no Spelt: um usuário por pessoa, com o papel e a situação de lá.
 *
 * O membro chega no formato do `CustomerUserDTO` do Spelt (`id`, `customer_id`, `name`, `email`, `role`, `is_owner`,
 * `status`) por três caminhos, todos por aqui:
 * - o `user` do SSO (AccountService::upsertFromSso);
 * - os webhooks `seller.customer.user.created|updated|removed` (WebhookProcessor);
 * - o `GET /customer/{id}/user` do spelt:members:reconcile, que cura evento perdido.
 *
 * O Spelt é a fonte: o `role` que ele manda já é o efetivo (o dono vale sempre `admin`). Membro fora de `active` ou
 * removido fica inativo e perde os tokens na hora: sem isso, quem saiu do time do cliente seguiria entrando até o token
 * vencer (`services.spelt.session_ttl_days`).
 */
class MemberSync
{
    /** Cria ou atualiza o usuário do membro. Membro inativo no Spelt sai daqui inativo e sem token. */
    public function apply(Account $account, array $member): User
    {
        $user = $this->find($account, (string) $member['id'], $member['email'] ?? null) ?? new User(['account_id' => $account->id]);

        if (! $user->exists) {
            $user->password = Hash::make(Str::random(40)); // SSO-only — senha aleatória, não usada
        }

        $user->spelt_user_id = (string) $member['id'];
        $user->name = ($member['name'] ?? null) ?: ($member['email'] ?? $user->name);
        $user->email = $member['email'] ?? $user->email;
        $user->role = UserRole::tryFrom((string) ($member['role'] ?? ''));
        $user->status = ($member['status'] ?? null) === 'active' ? UserStatus::ACTIVE : UserStatus::INACTIVE;
        $user->save();

        if (! $user->isActive()) {
            $user->tokens()->delete();
        }

        return $user;
    }

    /** Membro removido no Spelt: inativo e sem token. O usuário fica (o registro de acesso e a autoria apontam para ele). */
    public function remove(Account $account, string $speltUserId): void
    {
        $user = User::query()->where('account_id', $account->id)->where('spelt_user_id', $speltUserId)->first();

        if ($user) {
            $this->deactivate($user);
        }
    }

    /**
     * Confere a conta inteira contra a lista do Spelt: aplica cada membro e desativa quem não está nela, inclusive o
     * usuário antigo com o e-mail da conta que nenhum membro adotou.
     *
     * @param  array<int,array>  $members
     * @return array{applied:int, deactivated:int}
     */
    public function reconcile(Account $account, array $members): array
    {
        $kept = [];

        foreach ($members as $member) {
            if (! empty($member['id'])) {
                $kept[] = $this->apply($account, $member)->id;
            }
        }

        $deactivated = 0;

        User::query()
            ->where('account_id', $account->id)
            ->whereNotIn('id', $kept)
            ->where('status', UserStatus::ACTIVE)
            ->each(function (User $user) use (&$deactivated) {
                $this->deactivate($user);
                $deactivated++;
            });

        return ['applied' => count($kept), 'deactivated' => $deactivated];
    }

    /**
     * Pelo id do Spelt; sem ele, pelo e-mail na conta. O e-mail adota o usuário antigo (o da conta, sem
     * `spelt_user_id`) e o de um membro removido cujo e-mail voltou em outro membro — o Spelt não repete e-mail entre
     * membros, e a chave única da tabela é conta + e-mail. O registro de acesso copia o `spelt_user_id` de cada linha.
     */
    private function find(Account $account, string $speltUserId, ?string $email): ?User
    {
        return User::query()->where('account_id', $account->id)->where('spelt_user_id', $speltUserId)->first()
            ?? ($email ? User::query()->where('account_id', $account->id)->where('email', $email)->first() : null);
    }

    private function deactivate(User $user): void
    {
        $user->forceFill(['status' => UserStatus::INACTIVE])->save();
        $user->tokens()->delete();
    }
}
