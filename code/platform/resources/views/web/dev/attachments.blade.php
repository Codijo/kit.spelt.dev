@extends('layouts.guard')

@section('title', 'Exemplo · Anexos')

@section('content')
    {{--
        Tela de exemplo do cartão de anexos. Só existe em desenvolvimento.

        Mostra o cartão nos dois lugares em que ele vive num produto: a coluna da direita de
        um detalhe e dentro de um drawer. Os dois são instâncias independentes do mesmo
        componente, lendo o mesmo dono.
    --}}
    <div x-data="attachmentsDemo('{{ $ownerId }}')">
        <x-layout.breadcrumb :items="[['label' => 'Exemplo de anexos', 'url' => route('dev.attachments')]]" />

        <div class="mt-4">
            <x-layout.title title="Cartão de anexos"
                subtitle="Tela de exemplo, só em desenvolvimento. Escolha um uso do AttachmentCatalog da API e um dono." />
        </div>

        <form method="GET" action="{{ route('dev.attachments') }}"
            class="mt-6 flex flex-wrap items-end gap-3 rounded-lg border border-border-light bg-canvas-white p-4 shadow-subtle">
            <label class="block">
                <span class="block text-xs font-medium text-steel-gray">Uso (<code>type</code>)</span>
                <input type="text" name="type" value="{{ $type }}" placeholder="deal" required
                    class="mt-1.5 block w-44 rounded-md border border-border-muted px-3 py-2 text-sm focus:border-accent-blue focus:outline-none focus:ring-2 focus:ring-accent-blue/20">
            </label>

            <label class="block">
                <span class="block text-xs font-medium text-steel-gray">Dono (<code>id</code>)</span>
                <input type="text" name="id" x-model="ownerInput" placeholder="id do registro" required
                    class="mt-1.5 block w-80 max-w-full rounded-md border border-border-muted px-3 py-2 font-mono text-sm focus:border-accent-blue focus:outline-none focus:ring-2 focus:ring-accent-blue/20">
            </label>

            <button type="button" @click="useMyUser()"
                class="rounded-md border border-border-muted bg-canvas-white px-3 py-2 text-sm font-medium text-steel-gray hover:bg-subtle-ash">
                Meu usuário
            </button>
            <button type="button" @click="useMyAccount()"
                class="rounded-md border border-border-muted bg-canvas-white px-3 py-2 text-sm font-medium text-steel-gray hover:bg-subtle-ash">
                Minha conta
            </button>

            <button type="submit"
                class="rounded-md bg-accent-blue px-4 py-2 text-sm font-medium text-white hover:bg-accent-blue/90">
                Abrir
            </button>
        </form>

        {{-- Os três usos que a API traz só em `local` (AttachmentCatalog::examples()), já com o dono certo. --}}
        <p class="mt-3 text-sm text-linear-gray-dark">
            Usos de exemplo da API:
            <a class="font-medium text-accent-blue hover:underline"
                :href="'{{ route('dev.attachments') }}?type=example_document&id=' + ($store.me.user?.id || '')">documentos (privado, até 3)</a>
            ·
            <a class="font-medium text-accent-blue hover:underline"
                :href="'{{ route('dev.attachments') }}?type=example_avatar&id=' + ($store.me.user?.id || '')">foto (pública, troca)</a>
            ·
            <a class="font-medium text-accent-blue hover:underline"
                :href="'{{ route('dev.attachments') }}?type=example_contract&id=' + ($store.me.account?.id || '')">contrato da conta (só admin)</a>
        </p>

        @if ($type === '' || $ownerId === '')
            <div class="mt-6 rounded-lg border border-dashed border-border-muted bg-canvas-white/40 p-10 text-center">
                <p class="text-sm font-medium text-linear-gray-dark">Informe o uso e o dono para ver o cartão.</p>
                <p class="mt-1 text-sm text-linear-gray-light">
                    O uso é a chave de uma entrada do <code>AttachmentCatalog</code> na API; o dono é o id de um
                    registro do model que a entrada declara, dentro da sua conta.
                </p>
            </div>
        @else
            <div class="mt-6 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div class="space-y-4 lg:col-span-2">
                    <x-layout.section-card title="Como o cartão entra numa tela">
                        <p class="text-sm text-steel-gray">Uma linha, em qualquer tela que tenha o dono carregado:</p>
                        <pre class="mt-3 overflow-x-auto rounded-md bg-subtle-ash px-3 py-2 font-mono text-xs text-ink-black">&lt;x-shared.attachments type="{{ $type }}" owner="item.id" /&gt;</pre>
                        <p class="mt-3 text-sm text-steel-gray">
                            Tipos aceitos, tamanho, quantidade e quem pode enviar vêm da API a cada carga. À direita, o
                            cartão como ele aparece na coluna de controles de um detalhe.
                        </p>
                    </x-layout.section-card>

                    <x-layout.section-card title="O que conferir">
                        <ul class="list-disc space-y-1.5 pl-5 text-sm text-steel-gray">
                            <li>Enviar pelo botão e arrastando um arquivo para cima do cartão, com a barra de progresso.</li>
                            <li>Arquivo fora do que o uso aceita: a mensagem aparece embaixo do botão.</li>
                            <li>No limite do uso, o botão fica desabilitado e o motivo aparece embaixo dele.</li>
                            <li>Baixar entrega o arquivo com o nome original.</li>
                            <li>Excluir pede confirmação antes de apagar.</li>
                            <li>Uso público mostra a miniatura da imagem.</li>
                        </ul>
                    </x-layout.section-card>

                    <x-layout.section-card title="Dentro de um drawer" :open="false">
                        <p class="text-sm text-steel-gray">
                            O mesmo dono, com a versão <code>bare</code> (só o corpo, sem a moldura do cartão).
                        </p>

                        <div class="mt-3">
                            <x-ui.modal title="Arquivos" size="40%" position="right" layout="drawer" xMethod="attachmentsDemo">
                                @slot('trigger')
                                    <button type="button"
                                        class="rounded-md border border-border-muted bg-canvas-white px-3 py-2 text-sm font-medium text-steel-gray hover:bg-subtle-ash">
                                        Abrir o drawer
                                    </button>
                                @endslot

                                <div class="p-6">
                                    <x-shared.attachments :type="$type" owner="appliedOwnerId" bare />
                                </div>
                            </x-ui.modal>
                        </div>
                    </x-layout.section-card>
                </div>

                <div class="space-y-4">
                    <x-shared.attachments :type="$type" owner="appliedOwnerId"
                        subtitle="Os arquivos deste registro."
                        empty="Nada enviado ainda. Use o botão abaixo ou arraste um arquivo para cá." />
                </div>
            </div>
        @endif
    </div>

    @vite('resources/views/web/dev/attachments.js')
@endsection
