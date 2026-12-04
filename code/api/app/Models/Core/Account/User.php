<?php

namespace App\Models\Core\Account;

use App\Enums\Status\Core\UserStatus;
use App\Enums\Type\Core\UserRole;
use App\Traits\Concerns\Scope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Class User
 *
 * Usuário do produto, sempre vinculado a uma Account (= Tenant do Spelt espelhado).
 * É uma pessoa: o membro da conta no Spelt, com o papel de lá (`user` do SSO, webhooks
 * `seller.customer.user.*` e spelt:members:reconcile, pelo MemberSync). O kit é SSO-only e
 * NÃO gere senha — a coluna existe por compatibilidade com o Authenticatable e é
 * preenchida com valor aleatório na provisão. Ver docs/technical/starter-kit.md §12.
 *
 * Responsabilidades:
 * - Autenticar via token Sanctum (guard `api`)
 * - Manter a ponte com o User do Spelt (`spelt_user_id`)
 * - Servir de âncora do isolamento (`account_id` → forCurrentAccount)
 *
 * Regras de negócio ficam nos Services:
 * - App\Services\Core\Account\MemberSync — cria, atualiza e desativa o usuário a partir do membro do Spelt
 * - App\Services\Core\Account\AccountService — resolve conta + usuário no SSO
 *
 * @property string $id
 * @property string $account_id
 * @property string|null $spelt_user_id
 * @property string $name
 * @property string $email
 * @property string|null $avatar_url
 * @property UserStatus $status
 * @property UserRole|null $role
 * @property \Carbon\Carbon|null $email_verified_at
 * @property \Carbon\Carbon|null $last_login_at
 * @property array|null $metadata
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasUlids;
    use Notifiable;
    use Scope;

    protected $table = 'core_account_users';

    protected $fillable = [
        // === Relacionamentos ===
        'account_id',       // FK: Account dona — `forCurrentAccount()` opera aqui
        'spelt_user_id',    // Ponte com o User do Spelt (nullable)

        // === Identificação ===
        'name',
        'email',            // único por conta (unique account_id+email)
        'avatar_url',

        // === Status / acesso ===
        'status',           // UserStatus
        'role',             // UserRole — espelho do papel do membro no Spelt; nulo = opera
        'password',         // não gerido (SSO-only) — random na provisão
        'email_verified_at',
        'last_login_at',

        // === Livre ===
        'metadata',         // JSON livre por usuário
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'status' => UserStatus::class,
            'role' => UserRole::class,
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'metadata' => 'array',
        ];
    }

    // === RELACIONAMENTOS ===

    /** Conta (Tenant do Spelt) à qual o usuário pertence. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    // === BUSINESS LOGIC - ESTADO (consultas simples) ===

    public function isActive(): bool
    {
        return $this->status === UserStatus::ACTIVE;
    }

    /** Administra a conta (UserRole::managesAccount). Sem papel, opera. */
    public function isAdmin(): bool
    {
        return $this->role?->managesAccount() ?? false;
    }

    /** O token desta requisição é de uma sessão de suporte do Spelt (alguém do Seller no lugar do membro). */
    public function isImpersonated(): bool
    {
        $token = $this->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->impersonator_spelt_user_id !== null;
    }
}
