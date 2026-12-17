<p>{{ $institution->name }} · 60 segundos por pregunta</p>
@can('exams.manage')
@forelse ($exams as $exam)
<x-filament::section wire:key="exam-{{ $exam->id }}">
    <x-slot name="heading">{{ $exam->title }}</x-slot>
    <x-slot name="description">{{ $exam->name }} · {{ count(json_decode($exam->questions)) }} preguntas</x-slot>
    <x-slot name="headerEnd">{{ ($this->publishAction)(['id'=>$exam->id]) }}</x-slot>
    <div class="flex flex-wrap gap-3 pb-4">
        <x-filament::button tag="a" icon="heroicon-o-phone" :href="route('rehearsal.show', $exam->id).'#llamada'">Probar llamada</x-filament::button>
        <x-filament::button tag="a" color="gray" icon="heroicon-o-play" :href="route('rehearsal.show', $exam->id)">Simular evaluación</x-filament::button>
    </div>
    <details>
        <summary>Ver temario, escenario, preguntas y rúbrica</summary>
        <div class="space-y-3 py-3">
            <p>{{ $exam->syllabus }}</p><p>{{ $exam->scenario }}</p>
            @foreach(json_decode($exam->questions) as $question)<p>{{ $loop->iteration }}. {{ $question }}</p>@endforeach
            @if(filled($exam->expected))
                <strong>Respuestas esperadas</strong>
                <p style="white-space:pre-wrap">{{ $exam->expected }}</p>
            @endif
            <strong>Rúbrica</strong><p style="white-space:pre-wrap">{{ $exam->rubric }}</p>
        </div>
    </details>
</x-filament::section>
@empty
<x-filament::section>Crea una evaluación con los materiales de tu biblioteca para generar un enlace público.</x-filament::section>
@endforelse
@endcan
@can('attempts.review')
<x-filament::section>
    <x-slot name="heading">Intentos</x-slot>
    <ul>
    @forelse ($attempts as $attempt)
        <li><x-filament::link :href="route('attempts.review', $attempt->id)">{{ $attempt->title }} · {{ $attempt->name }}@if(!empty($attempt->participant_id)) ({{ $attempt->participant_id }})@endif</x-filament::link>
            ({{ !empty($attempt->suspended_at) ? 'suspendido' : ($attempt->finished_at ? 'finalizado' : 'pendiente') }})
            · <x-filament::link :href="route('attempts.pdf', $attempt->id)">Descargar PDF</x-filament::link></li>
    @empty <li>Aún no hay intentos.</li>
    @endforelse
    </ul>
</x-filament::section>
@endcan
