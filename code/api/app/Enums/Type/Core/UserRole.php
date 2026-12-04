<?php

namespace App\Enums\Type\Core;

/**
 * Papel do usuário — espelho do papel do membro no portal do Spelt (tela Membros), que é a fonte.
 *
 * O kit só separa uma coisa: quem administra a conta (`managesAccount()`) de quem opera. O que cada
 * papel pode além disso é regra do produto: acrescente um método aqui e use-o num middleware próprio.
 *
 * Papel desconhecido ou ausente opera, nunca administra: a ingestão usa `tryFrom()` e grava `null`.
 */
enum UserRole: string
{
    case ADMIN = 'admin';
    case OPERATIONS = 'operations';
    case SUPPORT = 'support';
    case FINANCIAL = 'financial';
    case MARKETING = 'marketing';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN => 'Administrador',
            self::OPERATIONS => 'Operações',
            self::SUPPORT => 'Suporte',
            self::FINANCIAL => 'Financeiro',
            self::MARKETING => 'Marketing',
        };
    }

    /** Pode o que configura a conta ou muda a assinatura (middleware `account.admin`). */
    public function managesAccount(): bool
    {
        return $this === self::ADMIN;
    }
}
