/**
 * Exemplo › Cartão de anexos (só em desenvolvimento).
 *
 * A tela quase não tem estado: o cartão (`<x-shared.attachments>`) cuida de tudo sozinho, e
 * é isso que ela existe para mostrar. O que mora aqui é só o dono que veio na URL e os
 * atalhos que preenchem o campo com um id que a pessoa logada certamente tem.
 */
function attachmentsDemo(ownerId) {
    return {
        // O dono APLICADO: é o que o cartão lê. Só muda recarregando a página pelo formulário.
        appliedOwnerId: ownerId,
        // O que está digitado no campo. Ligar o cartão direto aqui faria uma chamada à API
        // a cada tecla, todas com um id pela metade.
        ownerInput: ownerId,

        useMyUser() {
            this.ownerInput = this.$store.me.user?.id || '';
        },

        useMyAccount() {
            this.ownerInput = this.$store.me.account?.id || '';
        },
    };
}

document.addEventListener('alpine:init', () => window.Alpine.data('attachmentsDemo', attachmentsDemo));
