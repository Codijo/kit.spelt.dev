{{--
    O corpo do <x-shared.attachments>. Não é um componente: é incluído pelo cartão e pela
    versão `bare`, e espera `$type`, `$owner`, `$empty` e `$padded` no escopo do Blade.

    O `x-data` fica num elemento HTML comum, e não no `<x-shared.side-card>`, de propósito:
    num atributo de componente Blade a expressão do `owner` seria escapada duas vezes, e
    `item?.id ?? ''` chegaria ao navegador com as aspas trocadas por entidade.

    O `x-effect` é o que liga o cartão à tela: reavalia a expressão do dono a cada mudança
    do que ela lê, e o `setOwner()` só recarrega quando o id muda de fato.
--}}
<div x-data="attachmentsCard('{{ $type }}')" x-effect="setOwner({{ $owner }})"
    @dragover.prevent="dragging = canSend()" @dragleave.prevent="dragging = false" @drop.prevent="onDrop($event)"
    :class="dragging ? 'bg-accent-blue/5 ring-2 ring-inset ring-accent-blue/40' : ''"
    @class(['space-y-3 transition-colors', 'px-4 py-3' => $padded])>

    {{-- Sem dono ainda (o registro da tela está carregando) ou a lista a caminho. --}}
    <div x-show="!ownerId || loadingFiles" class="text-linear-gray-dark">
        <x-ui.spinner size="xs" label="Carregando…" />
    </div>

    {{-- A carga falhou: a frase e o caminho de volta, no lugar da lista. --}}
    <div x-show="loadError" x-cloak class="rounded-md border border-warm-orange/30 bg-warm-orange/10 px-3 py-2 text-sm text-warm-orange">
        <span x-text="loadError"></span>
        <button type="button" @click="refresh()" class="ml-1 font-medium underline">Tentar de novo</button>
    </div>

    <div x-show="ownerId && limits && !loadingFiles" x-cloak class="space-y-3">
        <p x-show="files.length === 0" class="text-sm text-linear-gray-dark">{{ $empty }}</p>

        <ul x-show="files.length > 0" class="divide-y divide-border-light">
            <template x-for="file in files" :key="file.id">
                <li class="flex items-center gap-2.5 py-2 first:pt-0 last:pb-0">
                    {{-- Miniatura só do arquivo público; o privado nunca usa a URL do bucket. --}}
                    <template x-if="thumbnail(file)">
                        <img :src="thumbnail(file)" alt="" loading="lazy"
                            class="h-9 w-9 shrink-0 rounded-md border border-border-light object-cover">
                    </template>
                    <template x-if="!thumbnail(file)">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-subtle-ash text-steel-gray">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                            </svg>
                        </span>
                    </template>

                    <button type="button" @click="download(file)" :disabled="downloadingId === file.id"
                        :title="`Baixar ${file.name}`" class="group min-w-0 flex-1 text-left disabled:opacity-60">
                        <span class="block truncate text-sm font-medium text-ink-black group-hover:text-accent-blue group-hover:underline"
                            x-text="file.name"></span>
                        <span class="block truncate text-xs text-linear-gray-light"
                            x-text="downloadingId === file.id ? 'Baixando…' : fileMeta(file)"></span>
                    </button>

                    {{-- Sem permissão, o X fica desabilitado e diz por quê: não some. --}}
                    <button type="button" @click="confirmRemove(file)"
                        :disabled="!canManage || removingId === file.id"
                        :title="canManage ? `Excluir ${file.name}` : 'Só quem administra a conta exclui este arquivo.'"
                        :aria-label="`Excluir ${file.name}`"
                        class="shrink-0 rounded-md p-1.5 text-linear-gray-light hover:bg-subtle-ash hover:text-red-600 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent disabled:hover:text-linear-gray-light">
                        <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </li>
            </template>
        </ul>

        <div class="space-y-1.5">
            <input type="file" x-ref="attachmentInput" class="hidden"
                :accept="acceptAttr()" :multiple="allowsMany()" @change="onPick($event)">

            {{-- A ação nunca some: indisponível vira desabilitada, com o motivo logo abaixo. --}}
            <button type="button" @click="pick()" :disabled="!canSend()" :title="blockReason()"
                class="inline-flex w-full items-center justify-center gap-2 rounded-md border border-border-muted bg-canvas-white px-3 py-2 text-sm font-medium text-steel-gray hover:bg-subtle-ash disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-canvas-white">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round"
                        d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5m-13.5-9L12 3m0 0 4.5 4.5M12 3v13.5" />
                </svg>
                <span x-text="sendLabel()"></span>
            </button>

            <div x-show="uploading" x-cloak class="h-1 w-full overflow-hidden rounded-full bg-subtle-ash"
                role="progressbar" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="progress">
                <div class="h-full bg-accent-blue transition-all" :style="`width: ${progress}%`"></div>
            </div>

            {{-- 422 da API: ao lado do campo, como manda o DESIGN.md §6. --}}
            <p x-show="fileError" x-cloak class="text-xs text-red-600" x-text="fileError"></p>

            <p x-show="blockReason()" x-cloak class="text-xs text-warm-orange" x-text="blockReason()"></p>

            {{-- Tipos, tamanho e quantidade vêm da API: nada disto está escrito no front. --}}
            <p x-show="!blockReason()" class="text-xs text-linear-gray-light"
                x-text="helpText() + (canSend() ? ' · ou arraste para cá' : '')"></p>
        </div>
    </div>
</div>
