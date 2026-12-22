@props([
    // Chave do AttachmentCatalog na API: `deal`, `avatar`…
    'type',
    // Expressão Alpine que devolve o id do dono dos arquivos (`deal.id`). Sem aspas duplas.
    'owner',
    'title' => 'Arquivos',
    'subtitle' => null,
    // A frase do cartão vazio: diga o que cabe aqui ("A proposta em PDF ou uma imagem.").
    'empty' => 'Nenhum arquivo por aqui ainda.',
    // Só o corpo, sem a moldura do cartão: para encaixar num contêiner que já tem título.
    'bare' => false,
])

{{--
    Cartão de anexos: lista, envia, baixa e exclui os arquivos de um dono.

    ── Como se instala ───────────────────────────────────────────────────────

    Uma linha, em qualquer tela que tenha o dono carregado:

        <x-shared.attachments type="deal" owner="deal.id" />

    `type` é a entrada do `AttachmentCatalog` na API (o produto declara lá onde aceita
    arquivo); `owner` é uma EXPRESSÃO avaliada no escopo da tela. Não há método a escrever
    nem mixin a espalhar: o cartão cria o próprio escopo (`attachmentsCard`, em
    `resources/js/modules/attachments.js`) e recarrega sozinho quando o dono muda — a tela
    que busca o registro depois do primeiro paint e o drawer que troca de linha funcionam
    sem nada a mais.

    ── Onde ele cabe ─────────────────────────────────────────────────────────

    Por padrão é um `<x-shared.side-card>`: vai na coluna da direita do detalhe, junto de
    Controles e Informações, ou dentro de um drawer. Com `bare` sai só o corpo.

    ── O que ele NÃO decide ──────────────────────────────────────────────────

    Tipos aceitos, tamanho, quantidade, se o envio está ligado e se este usuário pode enviar
    vêm da API a cada carga. Envio indisponível fica DESABILITADO com o motivo embaixo, nunca
    escondido.
--}}

@php
    $icon = ['M18.375 12.739l-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13'];
@endphp

@if ($bare)
    <div {{ $attributes }}>
        @include('components.shared._attachments_body', ['padded' => false])
    </div>
@else
    <x-shared.side-card :title="$title" :subtitle="$subtitle" :icon="$icon" {{ $attributes }}>
        @include('components.shared._attachments_body', ['padded' => true])
    </x-shared.side-card>
@endif
