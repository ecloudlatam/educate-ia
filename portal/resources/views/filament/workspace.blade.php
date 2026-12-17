<x-filament-panels::page>
    <style>
        .workspace section,.workspace article{margin-block:1rem;padding:1rem;border:1px solid #94a3b8;border-radius:.65rem}
        .workspace h2,.workspace h3{font-weight:650;margin-bottom:.7rem}
        .workspace label{display:block;margin-bottom:.7rem}
        .workspace input,.workspace select,.workspace textarea{display:block;width:100%;padding:.5rem;border:1px solid #94a3b8;border-radius:.35rem;background:transparent}
        .workspace select option{color:#0f172a}
        .workspace button{color:white;background:#115e59;padding:.5rem .85rem;border-radius:.35rem;margin-top:.5rem}
        .workspace a{text-decoration:underline}
    </style>
    <div class="workspace">
        @if ($errors->any())
            <ul role="alert" class="text-danger-600">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        @if (session('notice')) <p role="status">{{ session('notice') }}</p> @endif
        @include('filament.'.$content)
    </div>
</x-filament-panels::page>
