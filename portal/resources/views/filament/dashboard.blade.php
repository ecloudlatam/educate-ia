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
@php
    $tz = 'America/Guayaquil';
    $cedulas = collect($attempts)->pluck('participant_id')->filter()->unique()->sort()->values();
    $filterExams = $reportExams ?? collect();
@endphp
<x-filament::section>
    <x-slot name="heading">Intentos y reportes PDF</x-slot>
    <x-slot name="description">Filtra por cédula, mes o escenario evaluado y descarga el reporte consolidado o individual en PDF.</x-slot>

    <div
        x-data="{
            cedula: '',
            month: '',
            examId: '',
            status: 'all',
            matches(item) {
                if (this.cedula.trim() !== '' && !(item.cedula || '').includes(this.cedula.trim())) return false;
                if (this.month !== '' && item.month !== this.month) return false;
                if (this.examId !== '' && String(item.examId) !== String(this.examId)) return false;
                if (this.status !== 'all' && item.status !== this.status) return false;
                return true;
            },
            reset() {
                this.cedula = '';
                this.month = '';
                this.examId = '';
                this.status = 'all';
            }
        }"
        class="space-y-4"
    >
        <form method="get" action="{{ route('attempts.report.pdf') }}" class="grid gap-3 md:grid-cols-5 items-end p-4 rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50/70 dark:bg-gray-900/40">
            <div>
                <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1" for="filter-cedula">Cédula</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="filter-cedula"
                        name="cedula"
                        type="text"
                        list="attempt-cedulas"
                        x-model="cedula"
                        placeholder="Todas las cédulas"
                        autocomplete="off"
                    />
                </x-filament::input.wrapper>
                <datalist id="attempt-cedulas">
                    @foreach($cedulas as $c)<option value="{{ $c }}"></option>@endforeach
                </datalist>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1" for="filter-month">Mes</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="filter-month"
                        name="month"
                        type="month"
                        x-model="month"
                    />
                </x-filament::input.wrapper>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1" for="filter-exam">Escenario / evaluación</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="filter-exam" name="exam_id" x-model="examId">
                        <option value="">Todos los escenarios</option>
                        @foreach($filterExams as $item)
                            <option value="{{ $item->id }}">{{ $item->title }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            <div>
                <label class="block text-xs font-medium text-gray-600 dark:text-gray-300 mb-1" for="filter-status">Estado</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="filter-status" name="status" x-model="status">
                        <option value="all">Todos</option>
                        <option value="finished">Finalizados</option>
                        <option value="suspended">Suspendidos</option>
                        <option value="pending">Pendientes</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            <div class="flex flex-wrap gap-2">
                <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray" class="flex-1">
                    Descargar PDF
                </x-filament::button>
                <x-filament::button type="button" color="gray" x-show="cedula || month || examId || status !== 'all'" x-on:click="reset()">
                    Limpiar
                </x-filament::button>
            </div>
        </form>

        <ul class="divide-y divide-gray-200 dark:divide-gray-800">
        @forelse ($attempts as $attempt)
            @php
                $attemptStatus = ! empty($attempt->suspended_at) ? 'suspended' : (! empty($attempt->finished_at) ? 'finished' : 'pending');
                $attemptDate = now()->setTimestamp((int) ($attempt->effective_at ?? $attempt->expires_at))->timezone($tz);
                $attemptMonth = $attemptDate->format('Y-m');
            @endphp
            <li
                x-show="matches({ cedula: @js((string) ($attempt->participant_id ?? '')), month: @js($attemptMonth), examId: @js((int) $attempt->exam_id), status: @js($attemptStatus) })"
                class="py-2.5 flex flex-wrap items-center justify-between gap-2"
            >
                <div class="min-w-0">
                    <x-filament::link :href="route('attempts.review', $attempt->id)">
                        {{ $attempt->title }} · {{ $attempt->name }}@if(!empty($attempt->participant_id)) ({{ $attempt->participant_id }})@endif
                    </x-filament::link>
                    <span class="text-xs text-gray-500 dark:text-gray-400 ml-2">
                        {{ $attemptDate->format('d/m/Y H:i') }} ·
                        ({{ $attemptStatus === 'suspended' ? 'suspendido' : ($attemptStatus === 'finished' ? 'finalizado' : 'pendiente') }})
                    </span>
                </div>
                <x-filament::link :href="route('attempts.pdf', $attempt->id)" icon="heroicon-o-document-arrow-down">
                    PDF individual
                </x-filament::link>
            </li>
        @empty
            <li class="py-2 text-sm text-gray-500">Aún no hay intentos.</li>
        @endforelse
        </ul>
    </div>
</x-filament::section>
@endcan
