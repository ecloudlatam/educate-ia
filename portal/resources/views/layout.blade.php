<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', 'Educa IA')</title>
    <style>
        *{box-sizing:border-box} body{margin:0;background:#f3f6f8;color:#102a34;font:16px/1.5 system-ui,sans-serif}
        main{max-width:1050px;margin:0 auto;padding:2rem 1rem} header{display:flex;justify-content:space-between;align-items:center;gap:1rem}
        section,article{background:white;border:1px solid #cfdbe1;border-radius:12px;padding:1.25rem;margin:1rem 0}
        label{display:block;margin:.65rem 0} input,textarea,select{width:100%;font:inherit;padding:.55rem;border:1px solid #829aa5;border-radius:6px}
        textarea{min-height:5rem} button{background:#125346;color:white;border:0;border-radius:6px;padding:.6rem 1rem;font:inherit;cursor:pointer}
        button:disabled{opacity:.55;cursor:wait} a{color:#125346} video{background:#102a34;width:min(100%,520px);border-radius:8px}
        .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:1rem}
        .warning{color:#803504} li{margin:.35rem 0} pre{white-space:pre-wrap;font:inherit} [hidden]{display:none!important}
    </style>
    @filamentStyles
    @yield('assets')
</head>
<body><main>
@if ($errors->any())
    <ul role="alert" class="warning">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
@endif
@if (session('notice')) <p role="status">{{ session('notice') }}</p> @endif
@yield('content')
</main></body>
</html>
