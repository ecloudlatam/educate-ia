<x-filament-panels::page>
    <p>Hora de Ecuador continental · Cada enlace admite varios participantes sin cuenta.</p>
    @forelse($links as $link)
        @php($active = !$link->revoked_at && $link->expires_at > now()->timestamp)
        <x-filament::section wire:key="link-{{ $link->id }}">
            <x-slot name="heading">{{ $link->title }} · {{ $link->name }}</x-slot>
            <x-slot name="description">
                Creado {{ now()->setTimestamp($link->created_at)->timezone('America/Guayaquil')->format('d/m/Y H:i:s') }} ·
                Vencimiento {{ now()->setTimestamp($link->expires_at)->timezone('America/Guayaquil')->format('d/m/Y H:i:s') }}
            </x-slot>
            <x-slot name="headerEnd"><x-filament::badge :color="$active?'success':'gray'">{{ $active?'Activo':($link->revoked_at?'Revocado':'Vencido') }}</x-filament::badge></x-slot>
            @if($active)
            <div class="flex gap-3 items-center" x-data="{ label: 'Copiar enlace' }">
                <div class="flex-1"><x-filament::input.wrapper><x-filament::input readonly aria-label="Enlace público" x-ref="url" :value="route('practice.show',Illuminate\Support\Facades\Crypt::decryptString($link->secret))" onclick="this.select()" /></x-filament::input.wrapper></div>
                <x-filament::button x-on:click="navigator.clipboard.writeText($refs.url.value).then(()=>label='Copiado').catch(()=>{$refs.url.select();label='Copia manualmente'})"><span x-text="label"></span></x-filament::button>
                {{ ($this->revokeAction)(['id'=>$link->id]) }}
            </div>
            @endif
        </x-filament::section>
    @empty <x-filament::section>Genera un enlace desde Evaluaciones para verlo aquí.</x-filament::section>
    @endforelse
</x-filament-panels::page>
