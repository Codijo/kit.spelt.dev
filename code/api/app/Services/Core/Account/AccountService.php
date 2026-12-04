<?php

namespace App\Services\Core\Account;

use App\Enums\Status\Core\AccountStatus;
use App\Enums\Status\Core\UserStatus;
use App\Models\Core\Account\Account;
use App\Models\Core\Account\PersonalAccessToken;
use App\Models\Core\Account\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Cria/atualiza Account e User a partir dos payloads do Spelt (webhook e SSO).
 * SSO-only: o usuário nasce com senha aleatória (nunca usada). Spec §8.1/§8.2.
 *
 * Usuário é pessoa: nasce do membro do Spelt (`user` do SSO e eventos de membro, pelo MemberSync). Os webhooks de
 * conta, assinatura e crédito não criam usuário — o e-mail deles é o da conta, não o de alguém do time.
 */
class AccountService
{
    public function __construct(private readonly MemberSync $members) {}

    /** Garante a conta existir (por `spelt_tenant_id`). */
    public function ensure(string $speltTenantId, ?string $name = null): Account
    {
        $account = Account::firstOrCreate(
            ['spelt_tenant_id' => $speltTenantId],
            ['name' => $name ?: 'Conta', 'status' => AccountStatus::ACTIVE],
        );

        // Enriquece o nome placeholder quando um nome real chega depois — ex.: a conta nasceu
        // de um `credit.granted` (que não traz nome) antes do `customer.created`/SSO.
        if ($name && ! $account->wasRecentlyCreated && in_array($account->name, [null, '', 'Conta'], true)) {
            $account->forceFill(['name' => $name])->save();
        }

        return $account;
    }

    /** Cria/atualiza a conta a partir de um webhook. */
    public function upsertFromWebhook(array $data): Account
    {
        // CustomerDTO expõe o customer como `id`/`name`/`email`; DTOs de subscription/invoice/credit
        // trazem `customer_id`/`customer_name`/`customer_email`. Lê os dois, na ordem certa.
        $customerId = $data['customer_id'] ?? $data['id'];
        $name = $data['customer_name'] ?? $data['name'] ?? null;
        $email = $data['customer_email'] ?? $data['email'] ?? null;

        return $this->ensure($customerId, $name ?? $email);
    }

    /**
     * Resolve conta + usuário a partir do payload validado de SSO.
     *
     * Com `user` (o membro que entrou), um usuário por pessoa, com o papel do Spelt. Sem ele (Spelt antigo ou acesso
     * delegado, que o Spelt manda `null`), o usuário da conta pelo `tenant_email`, como era.
     */
    public function upsertFromSso(array $customer): array
    {
        $account = $this->ensure($customer['tenant_id'], $customer['tenant_name'] ?? $customer['tenant_email'] ?? null);
        $member = $customer['user'] ?? null;

        $user = is_array($member) && ! empty($member['id'])
            ? $this->members->apply($account, $member)
            : $this->upsertUser($account, $customer['tenant_email'], $customer['tenant_name'] ?? null);

        // Aprende o portal Customer do Seller a partir do payload do SSO (`panel_url` = .../guard).
        // É o que dispensa a env SPELT_CUSTOMER_PORTAL_URL: o managePortal() usa este valor.
        $panelUrl = $customer['panel_url'] ?? null;
        if ($panelUrl && $account->spelt_panel_url !== $panelUrl) {
            $account->forceFill(['spelt_panel_url' => $panelUrl])->save();
        }

        return [$account, $user];
    }

    public function upsertUser(Account $account, string $email, ?string $name = null, ?string $speltUserId = null): User
    {
        $user = User::firstOrNew(['account_id' => $account->id, 'email' => $email]);

        if (! $user->exists) {
            $user->name = $name ?: $email;
            $user->password = Hash::make(Str::random(40)); // SSO-only — senha aleatória, não usada
            $user->status = UserStatus::ACTIVE;
        }

        if ($speltUserId) {
            $user->spelt_user_id = $speltUserId;
        }

        $user->save();

        return $user;
    }

    /**
     * Encerra as sessões de todos os usuários da conta (tokens do Sanctum). Chamado quando a conta é suspensa ou
     * cancelada no Spelt; devolve quantos tokens caíram.
     */
    public function revokeSessions(Account $account): int
    {
        return PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $account->users()->select('id'))
            ->delete();
    }
}
