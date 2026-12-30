import axios from 'axios';

/** O dia em São Paulo (AAAA-MM-DD) de um instante, qualquer que seja o fuso do navegador. */
const businessDay = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit',
});

/**
 * Store global com o contexto do usuário (/me). Carregado UMA vez pela shell e
 * consumido por header, sidebar e páginas (identidade + gating sem refetch por tela).
 * Espelha o `tenantMe` do App do Spelt.
 */
export default () => ({
  loading: true,
  loaded: false,
  error: null,

  user: null,
  // Papel do membro no Spelt (`admin`, `operations`, `support`, `financial`, `marketing`) ou null. Só o Admin
  // administra a conta (rotas `account.admin` da API, como o link do portal).
  role: null,
  isAdmin: false,
  // Preenchido ({ name, email }) na sessão de suporte do Spelt: alguém do Seller no lugar do membro.
  impersonation: null,
  account: null,
  subscription: null,
  entitlements: {},
  creditBalance: 0,
  // Quem diz se a conta pode consumir é a API (`can_consume`), não o sinal do saldo: em plano com
  // excedente o saldo fica negativo e o consumo segue, indo para a fatura.
  canConsume: true,
  creditOverage: false,
  hasAccess: false,

  async load() {
    if (this.loaded) return;
    try {
      const { data } = await axios.get('/api/me');
      const d = data.data || {};
      this.user = d.user;
      this.role = d.user?.role ?? null;
      this.isAdmin = !!d.user?.is_admin;
      this.impersonation = d.impersonation ?? null;
      this.account = d.account;
      this.subscription = d.subscription;
      this.entitlements = d.entitlements || {};
      this.creditBalance = d.credit_balance ?? 0;
      this.canConsume = d.can_consume ?? this.creditBalance > 0;
      this.creditOverage = !!d.credit_overage;
      this.hasAccess = !!d.has_access;
      this.loaded = true;
    } catch (e) {
      this.error = 'Falha ao carregar sua conta.';
    } finally {
      this.loading = false;
    }
  },

  /**
   * Abre o portal Customer do Spelt (gestão/conversão) via SSO reverso. `target` é um caminho
   * opcional dentro do portal (ex.: '/guard/me/billing/subscription') para deep-link — honrado
   * quando o portal suportar redirect pós-SSO; sem ele, cai na raiz do portal.
   */
  async managePortal(target = null) {
    try {
      const { data } = await axios.post('/api/spelt/portal-link', target ? { target } : {});
      window.location.href = data.data.url;
    } catch (e) {
      // 403 = o papel do membro não administra a conta; a API já responde com o motivo.
      if (e.response?.status === 403 && e.response.data?.message) {
        this.error = e.response.data.message;
        window.Alpine?.store('flash')?.warning(this.error);
        return;
      }
      this.error = 'Não foi possível abrir o portal de assinatura.';
    }
  },

  // ── Conversão: o produto INSTIGA; a gestão/compra acontece no portal Customer ──

  trialEndsAt() {
    return this.subscription?.trial_ends_at ? new Date(this.subscription.trial_ends_at) : null;
  },
  isTrialing() {
    if (this.subscription?.status === 'trial') return true;
    const end = this.trialEndsAt();
    return !!end && end > new Date();
  },
  /**
   * Dias de CALENDÁRIO até o fim do teste, em São Paulo: 0 é hoje, 1 é amanhã. Contar blocos de 24h
   * diria "termina amanhã" na manhã do último dia.
   */
  trialDaysLeft() {
    const end = this.trialEndsAt();
    if (!end) return null;
    const days = (Date.parse(businessDay.format(end)) - Date.parse(businessDay.format(new Date()))) / 86400000;
    return Math.max(0, days);
  },

  /** Caminho no portal Customer para cada tipo de nudge. */
  portalTarget(action) {
    return {
      subscription: '/guard/me/billing/subscription',
      credits: '/guard/me/billing/credit',
    }[action] || null;
  },

  /**
   * Nudge de conversão mais relevante para o estado atual (ou null). Puramente derivado do /me.
   * Limite de "crédito baixo" = 5 (ajuste por produto). Prioridade: bloqueio > trial > créditos.
   */
  nudge() {
    if (!this.loaded) return null;

    if (!this.hasAccess) {
      return { key: 'blocked', tone: 'danger', text: 'Sua assinatura não está ativa.', cta: 'Regularizar', action: 'subscription' };
    }
    if (this.isTrialing()) {
      const d = this.trialDaysLeft();
      const plan = this.subscription?.plan_name;
      // Últimos dias → urgência (tom de alerta). Antes disso → conversão por valor, não só o prazo.
      if (d <= 1) {
        const when = d === 0 ? 'termina hoje' : 'termina amanhã';
        return { key: 'trial', tone: 'warning', action: 'subscription', cta: 'Assinar agora',
          text: `Seu teste ${when} — assine${plan ? ` o ${plan}` : ''} e não perca o acesso ao que você já criou.` };
      }
      return { key: 'trial', tone: 'accent', action: 'subscription', cta: 'Assinar agora',
        text: `Gostou${plan ? ` do ${plan}` : ''}? Assine agora e garanta acesso contínuo — seu teste acaba em ${d} dias.` };
    }
    if (!this.canConsume) {
      return { key: 'no_credits', tone: 'warning', text: this.consumeBlockReason(), cta: 'Comprar créditos', action: 'credits' };
    }
    // Plano com excedente: saldo baixo, zerado ou negativo é uso normal, vai para a fatura.
    if (this.creditOverage) return null;
    if (this.creditBalance <= 0) {
      return { key: 'no_credits', tone: 'warning', text: 'Seus créditos acabaram.', cta: 'Comprar créditos', action: 'credits' };
    }
    if (this.creditBalance <= 5) {
      const n = this.creditBalance;
      return { key: 'low_credits', tone: 'warning', text: `Você tem ${n} crédito${n === 1 ? '' : 's'} restante${n === 1 ? '' : 's'}.`, cta: 'Comprar créditos', action: 'credits' };
    }
    return null;
  },

  /**
   * Motivo de uma ação que consome crédito estar desabilitada, ou null quando ela pode rodar.
   * Uso na tela: `:disabled="!!$store.me.consumeBlockReason()"` e o texto como dica do botão.
   */
  consumeBlockReason() {
    if (!this.loaded || this.canConsume) return null;
    return this.creditOverage ? 'Sua conta atingiu o limite de consumo.' : 'Seus créditos acabaram.';
  },

  /** Entitlements como lista [ [chave, valor], ... ] para o front. */
  entitlementList() {
    return Object.entries(this.entitlements || {});
  },

  initials() {
    const name = (this.user?.name || '').trim();
    if (!name) return 'U';
    return name.split(/\s+/).slice(0, 2).map((w) => (w[0] || '').toUpperCase()).join('') || 'U';
  },
});
