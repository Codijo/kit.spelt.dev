{{-- Sessão de suporte do Spelt ("Entrar como cliente"): alguém da equipe está no lugar do membro, com o papel dele.
     O produto não abre essa sessão, só avisa. O aviso fica fixo enquanto durar, para ninguém confundir a sessão com
     a do próprio cliente. --}}
<div x-show="$store.me.impersonation" x-cloak class="px-6 pt-4 lg:px-8">
    <div class="flex items-center gap-2 rounded-lg border border-accent-blue/30 bg-accent-blue/5 px-4 py-2.5">
        <svg class="h-4 w-4 shrink-0 text-accent-blue" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
        </svg>
        <span class="text-sm text-ink-black">
            Sessão de suporte: <span class="font-medium" x-text="$store.me.impersonation?.name || $store.me.impersonation?.email"></span>
            está acessando como <span class="font-medium" x-text="$store.me.user?.name"></span>.
            O que for feito aqui fica registrado.
        </span>
    </div>
</div>
