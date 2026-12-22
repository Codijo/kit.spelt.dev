/**
 * O comportamento do cartão de anexos — `<x-shared.attachments type="deal" owner="deal.id" />`.
 *
 * ── Por que é global, e não um componente de tela ─────────────────────────
 *
 * O cartão aparece em qualquer tela que tenha um dono de arquivo (o detalhe de um Negócio, o
 * drawer de um Lead, a conta). Se o estado dele morasse no JS de cada tela, toda tela teria
 * de copiar envio, download, exclusão e os motivos de bloqueio — e a cópia diverge. Aqui o
 * componente cria o próprio escopo (`x-data="attachmentsCard('deal')"`) e a tela só diz QUEM
 * é o dono, por uma expressão.
 *
 * Fica em `window` pelo mesmo motivo dos helpers: o `x-data` do componente é uma expressão
 * avaliada no escopo global, antes de qualquer script de tela.
 *
 * ── O que vem da API e o que é daqui ──────────────────────────────────────
 *
 * Tipos aceitos, tamanho, quantidade, se o envio está ligado e se este usuário pode enviar:
 * tudo chega em `GET /api/file/attachments` (`limits`, `enabled`, `can_manage`). O front não
 * fixa número nenhum — só escolhe a frase. Quem decide de verdade é a API, no envio.
 *
 * ── O aviso para a tela ───────────────────────────────────────────────────
 *
 * Depois de enviar ou excluir, o cartão dispara `attachments-changed` (`{ type, ownerId }`), que
 * sobe pela árvore. A tela que mostra algo derivado dos arquivos (o histórico do registro) ouve
 * num elemento acima do cartão: `@attachments-changed="reload()"`.
 *
 * ⚠️ Os nomes de estado daqui (`files`, `limits`, `uploading`…) escondem os de mesmo nome da
 * tela DENTRO do cartão. A expressão do `owner` é avaliada nesse escopo: `deal.id` enxerga a
 * tela normalmente, `files[0].owner_id` enxergaria a lista do cartão.
 */
window.attachmentsCard = function attachmentsCard(type) {
    return {
        attachmentType: type,
        ownerId: null,

        files: [],
        limits: null,
        enabled: true,
        disabledReason: '',
        canManage: true,

        loadingFiles: false,
        loadError: '',
        uploading: false,
        progress: 0,
        fileError: '',
        removingId: null,
        downloadingId: null,
        dragging: false,
        cardElement: null,

        init() {
            this.cardElement = this.$el;
        },

        /**
         * O dono dos arquivos, vindo da expressão do componente (`x-effect`).
         *
         * Roda a cada mudança do que a expressão lê: a tela carrega o registro depois do
         * primeiro paint, e num drawer o dono troca a cada linha aberta. O `$nextTick` tira
         * a carga de dentro do efeito — senão tudo o que `refresh()` lê viraria dependência
         * dele, e cada resposta da API dispararia outra carga.
         */
        setOwner(id) {
            const next = id === undefined || id === null || id === '' ? null : String(id);

            if (next === this.ownerId) return;

            this.ownerId = next;
            this.files = [];
            this.limits = null;
            this.loadError = '';
            this.fileError = '';

            if (next) this.$nextTick(() => this.refresh());
        },

        /** `quiet` recarrega sem o "Carregando…": depois de enviar ou excluir, a lista já está na tela. */
        async refresh({ quiet = false } = {}) {
            if (! this.ownerId) return;

            const requested = this.ownerId;

            if (! quiet) this.loadingFiles = true;
            this.loadError = '';

            try {
                const { data } = await window.axios.get('/api/file/attachments', {
                    params: { type: this.attachmentType, id: requested },
                });

                // O dono mudou enquanto a resposta vinha: ela é de outro registro.
                if (requested !== this.ownerId) return;

                this.files = data.data.items;
                this.limits = data.data.limits;
                this.enabled = data.data.enabled;
                this.disabledReason = data.data.disabled_reason || '';
                this.canManage = data.data.can_manage;
            } catch (e) {
                if (requested !== this.ownerId) return;

                this.loadError = 'Não foi possível carregar os arquivos.';
            } finally {
                if (requested === this.ownerId) this.loadingFiles = false;
            }
        },

        // ── O envio pode acontecer? ──────────────────────────────────────────────

        atLimit() {
            return !! this.limits && ! this.limits.replace && this.files.length >= this.limits.max_files;
        },

        /**
         * O motivo de o envio estar bloqueado, ou vazio.
         *
         * A ação nunca some: sem bucket configurado, sem permissão ou no limite, o botão fica
         * desabilitado e esta frase aparece embaixo dele. Botão que desaparece vira chamado
         * de "a função sumiu".
         */
        blockReason() {
            if (! this.limits) return '';
            if (! this.enabled) return this.disabledReason || 'O envio de arquivos ainda não está disponível.';
            if (! this.canManage) return 'Só quem administra a conta envia este arquivo.';

            if (this.atLimit()) {
                return this.limits.max_files === 1
                    ? 'Já existe um arquivo aqui. Exclua-o para enviar outro.'
                    : `O limite aqui é de ${this.limits.max_files} arquivos. Exclua um para enviar outro.`;
            }

            return '';
        },

        canSend() {
            return !! this.ownerId && !! this.limits && ! this.uploading && this.blockReason() === '';
        },

        // ── Ações ────────────────────────────────────────────────────────────────

        pick() {
            if (this.canSend()) this.$refs.attachmentInput.click();
        },

        async onPick(event) {
            const picked = [...(event.target.files || [])];

            // Limpa antes de enviar: escolher o MESMO arquivo de novo (depois de um erro)
            // não dispararia `change` com o valor antigo ainda no input.
            event.target.value = '';

            await this.sendAll(picked);
        },

        async onDrop(event) {
            this.dragging = false;

            await this.sendAll([...(event.dataTransfer?.files || [])]);
        },

        /** Um de cada vez, e para no primeiro que falhar: a mensagem do erro é a daquele arquivo. */
        async sendAll(picked) {
            for (const file of picked) {
                if (! (await this.upload(file))) break;
            }
        },

        async upload(file) {
            if (! file || ! this.canSend()) return false;

            this.fileError = '';

            // O número é o da API (`limits`), não uma segunda cópia da regra: só evita mandar
            // dezenas de megabytes para ouvir "passou do limite" na volta.
            if (this.limits.max_kilobytes && file.size > this.limits.max_kilobytes * 1024) {
                this.fileError = `O arquivo passa do limite de ${this.maxSizeLabel()}.`;

                return false;
            }

            const owner = this.ownerId;
            const body = new FormData();
            body.append('type', this.attachmentType);
            body.append('id', this.ownerId);
            body.append('file', file);

            this.uploading = true;
            this.progress = 0;

            try {
                await window.axios.post('/api/file/attachments', body, {
                    onUploadProgress: (e) => {
                        if (e.total) this.progress = Math.round((e.loaded / e.total) * 100);
                    },
                });

                await this.refresh({ quiet: true });
                this.notifyChange(owner);
                this.$store.flash.success('Arquivo enviado.');

                return true;
            } catch (e) {
                await this.fail(e, 'Não foi possível enviar o arquivo. Tente de novo em instantes.');

                return false;
            } finally {
                this.uploading = false;
                this.progress = 0;
            }
        },

        /**
         * O download não é um link: precisa do cabeçalho de autorização.
         *
         * Baixa como blob e entrega ao navegador, como a tela de Exportações. Um `<a href>`
         * direto chegaria à API sem o Bearer e voltaria 401. E a URL do bucket não serve: o
         * arquivo privado só sai pela API, que confere a conta.
         */
        async download(file) {
            this.downloadingId = file.id;

            try {
                const response = await window.axios.get(`/api/file/attachments/${file.id}/download`, {
                    responseType: 'blob',
                });

                const url = URL.createObjectURL(response.data);
                const link = document.createElement('a');
                link.href = url;
                link.download = file.name;
                link.click();
                URL.revokeObjectURL(url);
            } catch (e) {
                await this.fail(e, 'Não foi possível baixar o arquivo. Tente de novo em instantes.');
                // 410 e 404: a lista da tela está velha.
                this.refresh({ quiet: true });
            } finally {
                this.downloadingId = null;
            }
        },

        confirmRemove(file) {
            if (! this.canManage) return;

            this.$store.confirm.open({
                title: 'Excluir arquivo',
                message: `"${file.name}" é apagado agora e não volta.`,
                confirmText: 'Excluir',
                danger: true,
                onConfirm: () => this.remove(file),
            });
        },

        async remove(file) {
            const owner = this.ownerId;
            this.removingId = file.id;

            try {
                await window.axios.delete(`/api/file/attachments/${file.id}`);
                await this.refresh({ quiet: true });
                this.notifyChange(owner);
                this.$store.flash.success('Arquivo excluído.');
            } catch (e) {
                await this.fail(e, 'Não foi possível excluir o arquivo.');
            } finally {
                this.removingId = null;
            }
        },

        /**
         * Avisa a tela. O dono é o do começo da ação: num drawer, ele pode ter mudado no meio.
         *
         * Sai do cartão, e não por `$dispatch`: numa ação, o `$dispatch` parte do botão clicado, e o
         * de excluir já saiu da página com a linha do arquivo. O evento não chegaria a ninguém.
         */
        notifyChange(ownerId) {
            this.cardElement.dispatchEvent(new CustomEvent('attachments-changed', {
                detail: { type: this.attachmentType, ownerId },
                bubbles: true,
            }));
        },

        /**
         * Põe o erro da API no lugar dele: 422 ao lado do botão de envio, o resto no toast.
         *
         * A frase vem pronta da API. No download a resposta de erro chega como blob (foi o
         * que se pediu), então o JSON é lido de dentro dele.
         */
        async fail(e, fallback) {
            const status = e.response?.status;
            let data = e.response?.data;

            if (data instanceof Blob) {
                try {
                    data = JSON.parse(await data.text());
                } catch {
                    data = null;
                }
            }

            if (status === 422) {
                const errors = data?.errors || {};

                this.fileError = Object.values(errors).flat()[0] || data?.message || fallback;
                this.$store.flash.validation(Object.keys(errors).length ? errors : this.fileError);
            } else if (status === 413) {
                // O servidor recusou pelo tamanho antes de a aplicação ver o arquivo: não há JSON.
                this.fileError = 'Esse arquivo é grande demais para enviar por aqui.';
            } else {
                this.$store.flash.error(data?.message || fallback);
            }
        },

        // ── Apresentação ─────────────────────────────────────────────────────────

        /** O `accept` do input: `.pdf,.png`. Filtra o seletor; quem valida é a API. */
        acceptAttr() {
            return (this.limits?.extensions || []).map((ext) => `.${ext}`).join(',');
        },

        allowsMany() {
            return !! this.limits && this.limits.max_files > 1;
        },

        maxSizeLabel() {
            return window.formatBytes((this.limits?.max_kilobytes || 0) * 1024);
        },

        sendLabel() {
            if (this.uploading) return `Enviando… ${this.progress}%`;

            return this.limits?.replace && this.files.length > 0 ? 'Trocar arquivo' : 'Enviar arquivo';
        },

        /** "PDF, PNG · até 10 MB cada · até 10 arquivos" — tudo lido de `limits`. */
        helpText() {
            if (! this.limits) return '';

            const parts = [
                (this.limits.extensions || []).map((ext) => ext.toUpperCase()).join(', '),
                `até ${this.maxSizeLabel()}${this.allowsMany() ? ' cada' : ''}`,
            ];

            if (this.allowsMany()) parts.push(`até ${this.limits.max_files} arquivos`);
            if (this.limits.replace && this.limits.max_files === 1) parts.push('o envio novo substitui o atual');

            return parts.filter(Boolean).join(' · ');
        },

        /** Só o arquivo PÚBLICO tem miniatura: o privado nunca usa a URL do bucket. */
        thumbnail(file) {
            return file.is_public && file.url && String(file.mime_type || '').startsWith('image/') ? file.url : null;
        },

        fileMeta(file) {
            return [window.formatBytes(file.size), window.formatDate(file.created_at), file.uploaded_by]
                .filter(Boolean)
                .join(' · ');
        },
    };
};
