<x-filament-panels::page>
    @if($documents)
        <p class="text-sm text-gray-600 dark:text-gray-400">Sube un cuestionario con preguntas numeradas o en una tabla. Revisa y edita las preguntas antes de crear la evaluación.</p>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
