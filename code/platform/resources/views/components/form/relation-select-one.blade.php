@props([
    'model' => null,          // Alpine lvalue da FK — ex: "form.brand_id" (obrigatório)
    'options' => '[]',        // Alpine array de opções — ex: "brands" (obrigatório)
    'nameField' => 'name',    // prop de texto exibida
    'metaField' => null,      // prop opcional exibida em linha mono abaixo do nome (omitido = sem linha)
    'placeholder' => 'Buscar…',
    'emptyText' => 'Nenhum selecionado.',
    'allowClear' => true,
    'disabled' => 'false',    // expressão Alpine — ex: "!form.brand_id"
    'onChange' => '',         // statement Alpine rodado após selecionar/limpar — ex: "onBrandChange()"
    'focusNext' => null,      // seletor CSS do campo que recebe o foco após escolher — ex: "#plan-feature-value"
])
@php
    // Todas as expressões são avaliadas no escopo Alpine do PAI (form.*, options[]),
    // exceto rsQuery/rsOpen/rsChanging, que vêm do x-data efêmero deste componente.
    $selected = "({$options} || []).find(o => o.id === {$model})";
    $filtered = "({$options} || []).filter(o => !rsQuery || String(o.{$nameField} || '').toLowerCase().includes(rsQuery.toLowerCase()))";
    $selMeta  = $metaField ? "(sel.{$metaField} ?? '')" : null;
    $optMeta  = $metaField ? "(rs_opt.{$metaField} ?? '')" : null;
    $doAllowClear = ($allowClear === true || $allowClear === 'true');
    $after = trim($onChange) !== '' ? '; ' . $onChange : '';
    $focus = $focusNext ? "; setTimeout(() => document.querySelector('" . e($focusNext) . "')?.focus(), 60)" : '';
@endphp

{{--
  x-form.relation-select-one (variante CLIENT-SIDE) — seletor 1:1 (BelongsTo) sobre um
  array já carregado em memória. Mesmo visual do componente do App, sem busca assíncrona:
  filtra `options` no cliente. Não cria x-data do pai; herda `form.*`/`options[]` do escopo.

  <x-form.relation-select-one
      model="form.brand_id" options="brands"
      placeholder="Buscar marca…" empty-text="Nenhuma marca selecionada." />

  Com um item escolhido, a busca fica ESCONDIDA e o card mostra "Trocar" e o ×. "Trocar" abre
  a busca com o foco nela (Cancelar, Esc ou clicar fora com o campo vazio voltam ao card). Busca
  sempre à vista depois da escolha fazia o cursor piscar num campo que parecia o próximo do
  formulário, e o usuário digitava ali o valor de outro campo. Nome longo quebra em até 2 linhas
  e o meta desce para baixo do nome, truncado, com o texto inteiro no title: lado a lado, um meta
  longo empurrava o × para fora do card em coluna estreita. `focus-next` leva o foco ao campo
  seguinte quando o próximo passo é preencher algo sobre o item escolhido.
--}}
<div x-data="{ rsOpen: false, rsQuery: '', rsChanging: false }" class="relative"
    @click.outside="rsOpen = false; if (!rsQuery) rsChanging = false">

    {{-- Item selecionado --}}
    <template x-for="sel in ([{!! $selected !!}].filter(Boolean))" :key="sel.id">
        <div x-show="!rsChanging" class="flex items-center gap-2 rounded-lg border border-accent-blue/30 bg-accent-blue/5 py-2 pl-3 pr-1.5"
            :title="[sel.{{ $nameField }}{!! $selMeta ? ', ' . $selMeta : '' !!}].filter(Boolean).join(' · ')">
            <div class="min-w-0 flex-1">
                <p class="line-clamp-2 break-words text-sm font-medium leading-snug text-ink-black" x-text="sel.{{ $nameField }} || '—'"></p>
                @if($selMeta)
                    <p x-show="{!! $selMeta !!}" class="mt-0.5 truncate font-mono text-xs text-steel-gray" x-text="{!! $selMeta !!}"></p>
                @endif
            </div>
            <button type="button" :disabled="{!! $disabled !!}"
                @click="rsChanging = true; $nextTick(() => $refs.rsInput.focus())"
                class="shrink-0 rounded-md px-2 py-1 text-xs font-medium text-accent-blue hover:bg-accent-blue/10 transition disabled:cursor-not-allowed disabled:opacity-50">
                Trocar
            </button>
            @if($doAllowClear)
                <button type="button" @click="{!! $model !!} = ''; rsChanging = false{!! $after !!}" title="Remover"
                    class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-steel-gray hover:bg-red-50 hover:text-red-500 transition">
                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                </button>
            @endif
        </div>
    </template>
    <template x-if="!({!! $selected !!})">
        <p class="mb-2 text-sm text-steel-gray">{{ $emptyText }}</p>
    </template>

    {{-- Campo de busca: sem item escolhido, ou trocando --}}
    <div x-show="!({!! $selected !!}) || rsChanging">
        <div class="flex items-center gap-2 rounded-lg border border-border-light bg-subtle-ash focus-within:border-accent-blue focus-within:bg-canvas-white focus-within:ring-1 focus-within:ring-accent-blue/20 px-3 py-2"
            :class="({!! $disabled !!}) ? 'opacity-60' : ''">
            <svg class="h-4 w-4 shrink-0 text-steel-gray" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 15.803 7.5 7.5 0 0 0 15.803 15.803Z" />
            </svg>
            <input type="text" autocomplete="off" x-model="rsQuery" x-ref="rsInput"
                :disabled="{!! $disabled !!}"
                @focus="if (!({!! $disabled !!})) rsOpen = true"
                @keydown.escape="rsQuery = ''; rsOpen = false; rsChanging = false"
                placeholder="{{ $placeholder }}"
                class="min-w-0 w-full border-0 bg-transparent p-0 text-sm text-ink-black placeholder-steel-gray outline-none focus:ring-0">
            <button type="button" x-show="rsChanging" @click="rsQuery = ''; rsOpen = false; rsChanging = false"
                class="shrink-0 text-xs font-medium text-steel-gray hover:text-ink-black transition">
                Cancelar
            </button>
        </div>

        {{-- Dropdown de resultados --}}
        <div x-show="rsOpen" x-cloak
            class="absolute left-0 right-0 z-50 mt-1 max-h-64 overflow-y-auto rounded-lg border border-border-light bg-canvas-white shadow-lg">
            <template x-for="rs_opt in {!! $filtered !!}" :key="rs_opt.id">
                <button type="button"
                    @mousedown.prevent="{!! $model !!} = rs_opt.id; rsQuery = ''; rsOpen = false; rsChanging = false{!! $after !!}{!! $focus !!}"
                    :title="[rs_opt.{{ $nameField }}{!! $optMeta ? ', ' . $optMeta : '' !!}].filter(Boolean).join(' · ')"
                    class="flex w-full items-center gap-2 px-3 py-2 text-left transition hover:bg-subtle-ash"
                    :class="rs_opt.id === {!! $model !!} ? 'bg-accent-blue/5' : ''">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-ink-black" x-text="rs_opt.{{ $nameField }} || '—'"></p>
                        @if($optMeta)
                            <p x-show="{!! $optMeta !!}" class="truncate font-mono text-xs text-steel-gray" x-text="{!! $optMeta !!}"></p>
                        @endif
                    </div>
                </button>
            </template>
            <template x-if="({!! $filtered !!}).length === 0">
                <p class="px-3 py-2.5 text-sm text-steel-gray">Nenhum resultado.</p>
            </template>
        </div>
    </div>
</div>
