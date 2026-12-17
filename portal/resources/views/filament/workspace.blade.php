<x-filament-panels::page>
    <style>
        .workspace form > label{display:block;margin-bottom:1rem}
        .workspace form > label > div{margin-top:.35rem}
    </style>
    <div class="workspace space-y-5">
        @if ($errors->any())
            <ul role="alert" class="text-danger-600">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif
        @if (session('notice')) <p role="status">{{ session('notice') }}</p> @endif
        @include('filament.'.$content)
    </div>
</x-filament-panels::page>
