<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $book->title }} · Biblioteca</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.21/dist/katex.min.css" crossorigin="anonymous">
    <style>
        *{box-sizing:border-box}body{margin:0;background:#f2f5f4;color:#18343b;font:16px/1.55 system-ui,sans-serif}
        header{background:#123c40;color:white;padding:1.25rem 5vw}h1{font-size:1.35rem;margin:.25rem 0 1rem}
        small{font-size:.78rem;font-weight:600;letter-spacing:.04em}form,nav{display:flex;gap:.6rem;flex-wrap:wrap;align-items:center}
        input,button{font:inherit;border:0;padding:.6rem .85rem;border-radius:.5rem}input{flex:1;min-width:9rem;max-width:40rem}
        button{background:#a5f3da;color:#123c40;font-weight:650;cursor:pointer}
        main{display:grid;grid-template-columns:minmax(16rem,30%) minmax(0,1fr);gap:2rem;max-width:84rem;margin:1.5rem auto;padding:0 4vw}
        aside{max-height:80vh;overflow:auto;position:sticky;top:1rem}article{background:white;border-radius:1rem;padding:clamp(1rem,4vw,3.5rem);border:1px solid #d8e4df}
        a{color:#096959;text-underline-offset:3px}header a{color:white}aside a{display:block;padding:.6rem;border-radius:.5rem;text-decoration:none}
        aside a:hover,aside a[aria-current]{background:#d9eee8}aside a.sub{padding-left:1.6rem;font-size:.94rem}
        h2{font-size:1rem}h3{font-size:1.08rem;margin:0}nav{justify-content:space-between}section{border-top:1px solid #dae4e0;padding:1.2rem 0;overflow-wrap:anywhere}
        section:target{border-left:3px solid #148270;padding-left:1rem}mark{background:#ffeb99}p{white-space:pre-wrap;font:1.1rem/1.75 Georgia,serif}
        .reader-body{font:1.08rem/1.75 Georgia,serif;margin-top:.8rem}
        .reader-body p{margin:.75rem 0;white-space:normal}
        .reader-body h1,.reader-body h2,.reader-body h3,.reader-body h4,.reader-body h5,.reader-body h6{font-family:system-ui,sans-serif;color:#123c40;line-height:1.35;margin:1.15rem 0 .45rem}
        .reader-body h1{font-size:1.25rem}.reader-body h2{font-size:1.14rem}.reader-body h3{font-size:1.04rem}.reader-body h4,.reader-body h5,.reader-body h6{font-size:.98rem}
        .reader-body ul,.reader-body ol{margin:.65rem 0;padding-left:1.5rem}.reader-body li{margin:.35rem 0}
        .reader-body blockquote{margin:.9rem 0;padding:.5rem 1rem;border-left:3px solid #148270;background:#f6faf8;color:#27444b}
        .reader-body hr{border:0;border-top:1px solid #dae4e0;margin:1.1rem 0}
        .reader-body .table-wrap{overflow-x:auto;margin:1rem 0}
        .reader-body table{width:100%;border-collapse:collapse;font:.96rem/1.55 system-ui,sans-serif;background:#fff}
        .reader-body th,.reader-body td{border:1px solid #c9d9d3;padding:.6rem .8rem;text-align:left;vertical-align:top}
        .reader-body th{background:#edf5f2;color:#123c40;font-weight:650}
        .reader-body tr:nth-child(even) td{background:#fafcfb}
        .reader-body td:empty{min-width:10rem;height:2.4rem}
        .reader-body img{max-width:100%;max-height:32rem;height:auto;border-radius:.6rem;border:1px solid #d8e4df;margin:.85rem 0;display:block;background:#fff}
        .reader-body .math-inline .katex{font-size:1.02em}
        .reader-body .math-display{display:block;overflow-x:auto;margin:1rem 0;text-align:center}
        .meta{color:#516874;font-size:.85rem;margin:.8rem 0}.muted{color:#60727a}summary{cursor:pointer}
        @media(max-width:760px){main{display:block}aside{position:static;max-height:36vh;margin-bottom:1rem}}
    </style>
</head>
<body>
@php
    $url = fn ($number, $start = 0) => route('library.reader', ['material' => $book->id, 'q' => $query, 'page' => $number, 'offset' => $start]);
    $highlight = function ($text) use ($query) {
        if ($query === '') return e($text);
        $pieces = preg_split('/('.preg_quote($query, '/').')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        return implode('', array_map(fn ($value, $i) => $i % 2 ? '<mark>'.e($value).'</mark>' : e($value), $pieces, array_keys($pieces)));
    };
@endphp
<header>
    <small>BIBLIOTECA · LECTOR DE TEXTO</small>
    <h1>{{ $book->title }}</h1>
    <form method="get" action="{{ route('library.reader', $book->id) }}">
        <input type="search" name="q" maxlength="160" value="{{ $query }}" aria-label="Buscar en el libro" placeholder="Buscar por texto, tema o actividad">
        <button>Buscar</button>
        @if($query !== '')<a href="{{ route('library.reader', $book->id) }}">Limpiar</a>@endif
    </form>
</header>
<main>
    <aside>
        @if($query !== '')
            <h2>{{ $total }} {{ $total === 1 ? 'página encontrada' : 'páginas encontradas' }}</h2>
            @foreach($hits as $hit)
                <a href="{{ $url($hit['page'], $offset) }}#line-{{ $hit['line'] }}" @if($hit['page'] === $page) aria-current="page" @endif>
                    <small>Pág. {{ $hit['page'] }} del archivo @if($hit['printed']) · Pie {{ $hit['printed'] }} @endif</small><br>
                    {!! $highlight($hit['excerpt']) !!}
                </a>
            @endforeach
            <nav>
                @if($offset > 0)<a href="{{ $url(null, max(0, $offset-12)) }}">Anteriores</a>@endif
                @if($offset + 12 < $total)<a href="{{ $url(null, $offset+12) }}">Más resultados</a>@endif
            </nav>
        @endif
        <h2>Índice del documento</h2>
        @forelse($sections as $section)
            <a class="{{ $section->parent_id ? 'sub' : '' }}" href="{{ $url($section->page_start, $offset) }}#reading"
               @if($page >= $section->page_start && $page <= $section->page_end) aria-current="location" @endif>
                {{ $section->title }} <small>· {{ $section->page_start }}</small>
            </a>
        @empty
            <span>Sin capítulos identificados. Puedes recorrer las páginas.</span>
        @endforelse
    </aside>
    <article id="reading">
        <nav>
            @if($previous)<a href="{{ $url($previous, $offset) }}#reading">← Anterior</a>@endif
            <strong>Pág. {{ $page }} del archivo</strong>
            @if($next)<a href="{{ $url($next, $offset) }}#reading">Siguiente →</a>@endif
        </nav>
        <div class="meta">@if($printed) Número impreso detectado en el pie · {{ $printed }}<br>@endif{{ $path }}</div>
        @forelse($segments as $segment)
            <section id="line-{{ $segment['start'] }}">
                @if($segment['action'] === 'skip')
                    <details class="muted"><summary>Contenido fuera de la búsqueda · {{ $segment['kind'] }}</summary><div class="reader-body">{!! $segment['html'] !!}</div></details>
                @else
                    <small>{!! $highlight($segment['kind']) !!}</small>
                    <h3>{!! $highlight($segment['title'] ?: $segment['topic']) !!}</h3>
                    @if($segment['title'] && $segment['topic'] !== $segment['title'])<div class="meta">{!! $highlight($segment['topic']) !!}</div>@endif
                    <div class="reader-body">{!! $segment['html'] !!}</div>
                @endif
            </section>
        @empty
            <p>Esta página no contiene texto extraído.</p>
        @endforelse
    </article>
</main>
<script defer src="https://cdn.jsdelivr.net/npm/katex@0.16.21/dist/katex.min.js" crossorigin="anonymous"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    function renderAllMath() {
        if (!window.katex) return;
        document.querySelectorAll('.math-inline[data-tex], .math-display[data-tex]').forEach(function (el) {
            var tex = el.getAttribute('data-tex') || '';
            var displayMode = el.classList.contains('math-display');
            try {
                window.katex.render(tex, el, {
                    displayMode: displayMode,
                    throwOnError: false,
                    strict: 'ignore'
                });
            } catch (e) {
                // Keep raw fallback text if rendering fails
            }
        });
    }
    if (window.katex) {
        renderAllMath();
    } else {
        window.addEventListener('load', renderAllMath);
    }
});
</script>
</body>
</html>
