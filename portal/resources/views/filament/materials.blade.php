<x-filament-panels::page>
    @if($documents)<p>Sube un cuestionario con preguntas numeradas o en una tabla. Revisa y edita las preguntas antes de crear la evaluación.</p>@endif
    @forelse($items as $item)
    <x-filament::section wire:key="material-{{ $item->id }}">
        <x-slot name="heading">{{ $item->title }}</x-slot>
        <x-slot name="description">{{ $item->name }} · {{ $item->updated_at }} UTC</x-slot>
        <x-slot name="headerEnd">{{ ($this->editAction)(['id'=>$item->id]) }}</x-slot>
        @if($item->parse_job)
            <p @if($item->updated_at === $item->created_at && now()->subMinutes(5)->lt($item->created_at)) wire:poll.8s.visible="refreshDocument({{ $item->id }})" @endif>Procesando en LlamaCloud…</p>
            <x-filament::button wire:click="refreshDocument({{ $item->id }})" wire:loading.attr="disabled">Consultar extracción</x-filament::button>
        @else
            <div style="white-space:pre-wrap">{{ $item->body ?: 'No se detectaron preguntas. Edita el cuestionario para completarlo.' }}</div>
        @endif
    </x-filament::section>
    @empty
        <x-filament::section>Todavía no hay elementos. Usa las acciones de arriba para comenzar.</x-filament::section>
    @endforelse
</x-filament-panels::page>
