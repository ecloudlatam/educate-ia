@php
    $pageLabel = static fn ($section) => $section->page_start == $section->page_end
        ? 'Pág. '.$section->page_start : 'Págs. '.$section->page_start.'–'.$section->page_end;
    $pageUrl = static fn ($section) => route('library.reader', ['material' => $record->id, 'page' => $section->page_start]).'#reading';
    $subCount = $children->sum(fn ($group) => $group->count());
@endphp
<div class="book-index" x-data="{
    query: '', opened: [], count: {{ $roots->count() }},
    norm(s) { return s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase() },
    matches(el) { return this.norm(el.textContent).includes(this.norm(this.query)) },
    toggle(id) { this.opened = this.opened.includes(id) ? this.opened.filter(x => x !== id) : [...this.opened, id] },
    filter() {
        this.count = 0
        for (const group of this.$refs.list.children) {
            const parent = this.matches(group.querySelector('.bi-title'))
            let visible = parent
            for (const row of group.querySelectorAll('.bi-child')) {
                row.hidden = !parent && !this.matches(row)
                if (!row.hidden) visible = true
            }
            group.hidden = !visible
            if (visible) this.count++
        }
    }
}">
    <style>
        .book-index{--line:#dce5e5;--muted:#51666d;--ink:#182e34;--accent:#0f766e;--tint:#e8f7f4;--panel:#f7faf9;color:var(--ink);font-size:.9rem;line-height:1.45}
        .dark .book-index{--line:#39464d;--muted:#b2c4c8;--ink:#f1f6f6;--accent:#5eead4;--tint:#113d3a;--panel:#1d282c}
        .book-index [hidden]{display:none!important}
        .book-index .bi-top,.book-index .bi-tools,.book-index .bi-head,.book-index .bi-child,.book-index .bi-toggle{display:flex;align-items:center;gap:.8rem}
        .book-index .bi-top,.book-index .bi-tools{justify-content:space-between;flex-wrap:wrap}
        .book-index .bi-top{padding:1.1rem;border-radius:1rem;background:var(--tint)}
        .book-index h3{font-size:1.08rem;font-weight:700;letter-spacing:-.02em}
        .book-index .bi-meta{font-size:.8rem;color:var(--muted);margin-top:.2rem}
        .book-index .bi-read{background:#0f766e;color:white;border-radius:.6rem;padding:.55rem .95rem;font-weight:600}
        .book-index .bi-tools{margin:1rem 0}
        .book-index .bi-search{display:flex;align-items:center;gap:.55rem;flex:1;min-width:12rem;border:1px solid var(--line);border-radius:.65rem;padding:.55rem .8rem;color:var(--muted)}
        .book-index .bi-search:focus-within{outline:2px solid var(--accent)}
        .book-index .bi-search input{min-width:0;width:100%;font:inherit;color:var(--ink);padding:0;background:transparent;border:0;box-shadow:none;outline:0}
        .book-index .bi-tools button,.book-index a:not(.bi-read){font-weight:600;color:var(--accent);font-size:.83rem}
        .book-index a:hover,.book-index .bi-tools button:hover{text-decoration:underline}
        .book-index .bi-list{display:grid;gap:.65rem;max-height:49vh;overflow:auto;padding:2px .3rem 2px 2px}
        .book-index .bi-group{border:1px solid var(--line);border-radius:.8rem}
        .book-index .bi-head{padding:.95rem;background:var(--panel);border-radius:.8rem}
        .book-index .bi-toggle{flex:1;min-width:0;text-align:left}
        .book-index .bi-toggle:disabled{opacity:1;cursor:default}
        .book-index .bi-title{display:block;font-weight:650;overflow-wrap:anywhere}
        .book-index .bi-num{flex:none;padding:.36rem .5rem;background:var(--tint);color:var(--accent);font-size:.8rem;font-weight:700;border-radius:.5rem;font-variant-numeric:tabular-nums}
        .book-index .bi-page{white-space:nowrap;color:var(--muted);font-size:.8rem;font-variant-numeric:tabular-nums}
        .book-index .bi-child{justify-content:space-between;border-top:1px solid var(--line);padding:.7rem 1rem .7rem 3.9rem;font-size:.85rem;overflow-wrap:anywhere}
        .book-index .bi-note{color:var(--muted);font-size:.83rem;margin:.8rem 0}
        @media(max-width:560px){.book-index .bi-head,.book-index .bi-child{gap:.45rem;padding:.7rem}.book-index .bi-num{display:none}.book-index .bi-child{padding-left:1.25rem}.book-index .bi-page{font-size:.72rem}}
    </style>
    <div class="bi-top">
        <div>
            <h3>Índice del documento</h3>
            <div class="bi-meta">
                @if($record->page_count){{ $record->page_count }} {{ $record->page_count == 1 ? 'página' : 'páginas' }} · @endif
                {{ $roots->count() }} {{ $roots->count() === 1 ? 'sección' : 'secciones' }} · {{ $subCount }} {{ $subCount === 1 ? 'subtema' : 'subtemas' }}
            </div>
        </div>
        @if($hasReader)
            <a class="bi-read" href="{{ route('library.reader', $record->id) }}" target="_blank" rel="noopener">Abrir lector ↗</a>
        @endif
    </div>
    @if($record->parse_job)
        <p class="bi-note">Estamos procesando las páginas. El índice aparecerá al finalizar.</p>
    @elseif(!$hasReader)
        <p class="bi-note">Este documento no tiene análisis por página. Usa «Reconstruir índice» para actualizar las secciones y habilitar el lector.</p>
    @elseif($roots->isEmpty())
        <p class="bi-note">No se identificaron capítulos. Puedes explorar el contenido desde el lector.</p>
    @endif
    @if($roots->isNotEmpty())
        <div class="bi-tools">
            <label class="bi-search">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
                <input type="search" x-model="query" x-on:input="query = $event.target.value; filter()" x-on:keydown.enter.prevent
                    aria-label="Buscar en el índice" placeholder="Buscar capítulo o subtema">
            </label>
            @if($subCount)
                <button type="button" x-show="!norm(query)" x-on:click="opened = opened.length ? [] : @js($children->keys()->map(fn ($key) => (int) $key)->values())"
                    x-text="opened.length ? 'Contraer todo' : 'Expandir todo'">Expandir todo</button>
            @endif
        </div>
        <div class="bi-list" x-ref="list">
            @foreach($roots as $root)
                @php($items = $children->get($root->id, collect()))
                <div class="bi-group">
                    <div class="bi-head">
                        <button type="button" class="bi-toggle" @disabled($items->isEmpty())
                            @if($items->isNotEmpty())
                                x-on:click="toggle({{ $root->id }})"
                                x-bind:aria-expanded="opened.includes({{ $root->id }}) || !!norm(query)"
                                aria-controls="subtopics-{{ $root->id }}"
                            @endif>
                            <span class="bi-num">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                            <span>
                                <span class="bi-title">{{ $root->title }}</span>
                                @if($items->isNotEmpty())
                                    <span class="bi-meta">{{ $items->count() }} {{ $items->count() === 1 ? 'subtema' : 'subtemas' }}
                                        <span aria-hidden="true" x-text="opened.includes({{ $root->id }}) || norm(query) ? '▴' : '▾'"></span>
                                    </span>
                                @endif
                            </span>
                        </button>
                        <span class="bi-page">
                            @if($hasReader)<a href="{{ $pageUrl($root) }}" target="_blank" rel="noopener">{{ $pageLabel($root) }} ↗</a>
                            @else{{ $pageLabel($root) }}@endif
                        </span>
                    </div>
                    @if($items->isNotEmpty())
                        <div id="subtopics-{{ $root->id }}" x-cloak x-show="opened.includes({{ $root->id }}) || !!norm(query)">
                            @foreach($items as $child)
                                <div class="bi-child">
                                    <span>{{ $child->title }}</span>
                                    <span class="bi-page">
                                        @if($hasReader)<a href="{{ $pageUrl($child) }}" target="_blank" rel="noopener">{{ $pageLabel($child) }} ↗</a>
                                        @else{{ $pageLabel($child) }}@endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
        <p class="bi-note" role="status" x-cloak x-show="count === 0">No hay coincidencias en el índice. Prueba con otro término.</p>
        <p class="bi-note">La numeración corresponde a las páginas del archivo.</p>
    @endif
</div>
