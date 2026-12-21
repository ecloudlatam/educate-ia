<x-filament-panels::page>
    {{ $this->table }}

    <x-filament::modal
        id="study-plan-chat-modal"
        width="7xl"
        :close-by-clicking-away="false"
    >
        @if ($this->activePlan)
            @php
                $plan = $this->activePlan;
                $planJson = is_array($plan->plan_json) ? $plan->plan_json : null;
                $sections = $this->activeSections;
                $stageLabel = match ($plan->stage) {
                    'plan_generated' => 'Plan ERCA generado · v' . $plan->version,
                    'awaiting_summary_approval' => 'Validando resumen del tramo',
                    default => 'Esperando páginas o unidad',
                };
            @endphp

            <x-slot name="heading">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-semibold">{{ $plan->title }}</span>
                        <span class="ml-2 inline-flex items-center rounded-md bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700 dark:bg-primary-950 dark:text-primary-300">
                            {{ strtoupper($plan->methodology) }}
                        </span>
                        <span class="ml-1 inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                            {{ $stageLabel }}
                        </span>
                    </div>
                </div>
            </x-slot>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-12" style="min-height: 66vh;">
                {{-- Columna izquierda: Chat conversacional --}}
                <div class="flex flex-col rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900 lg:col-span-7">
                    <div class="flex items-center justify-between border-b border-gray-200 px-4 py-2.5 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
                        <span><strong>Libro:</strong> {{ $plan->material?->title ?? '—' }}</span>
                        <span><strong>Hilo:</strong> <code>{{ \Illuminate\Support\Str::limit($plan->thread_id, 22) }}</code></span>
                    </div>

                    <div
                        class="flex-1 space-y-3 overflow-y-auto p-4"
                        style="max-height: 50vh;"
                        x-data
                        x-init="$el.scrollTop = $el.scrollHeight"
                        x-effect="$el.scrollTop = $el.scrollHeight"
                    >
                        @foreach ($plan->messages as $msg)
                            <div class="flex {{ $msg->role === 'user' ? 'justify-end' : 'justify-start' }}">
                                <div class="max-w-[85%] rounded-2xl px-4 py-2.5 text-sm shadow-sm {{ $msg->role === 'user'
                                    ? 'bg-primary-600 text-white'
                                    : 'bg-gray-100 text-gray-900 dark:bg-gray-800 dark:text-gray-100' }}">
                                    <div class="mb-1 text-[11px] font-semibold opacity-75">
                                        {{ $msg->role === 'user' ? 'Docente' : 'Asistente Educa IA' }}
                                    </div>
                                    <div class="whitespace-pre-line leading-relaxed">{{ $msg->content }}</div>
                                </div>
                            </div>
                        @endforeach

                        <div wire:loading wire:target="sendChatMessage,useQuickPrompt" class="flex justify-start">
                            <div class="rounded-2xl bg-gray-100 px-4 py-2.5 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                Procesando con el agente de planificación…
                            </div>
                        </div>
                    </div>

                    {{-- Acciones rápidas según la etapa --}}
                    <div class="flex flex-wrap gap-2 border-t border-gray-100 px-4 py-2 dark:border-gray-800">
                        @if ($plan->stage === 'awaiting_summary_approval')
                            <button
                                type="button"
                                wire:click="useQuickPrompt('Sí, me parece bien el resumen. Genera la planificación con metodología ERCA.')"
                                wire:loading.attr="disabled"
                                class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-emerald-500"
                            >
                                Aprobar resumen y generar plan ERCA
                            </button>
                            <button
                                type="button"
                                wire:click="useQuickPrompt('No me parece del todo, quiero ajustar el enfoque del resumen.')"
                                wire:loading.attr="disabled"
                                class="rounded-lg bg-amber-100 px-3 py-1.5 text-xs font-medium text-amber-800 hover:bg-amber-200 dark:bg-amber-900/40 dark:text-amber-200"
                            >
                                Refutar resumen
                            </button>
                        @elseif ($plan->stage === 'plan_generated')
                            <button
                                type="button"
                                wire:click="useQuickPrompt('Ajusta la fase de Experiencia para que sea una actividad grupal práctica de 15 minutos.')"
                                wire:loading.attr="disabled"
                                class="rounded-lg bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-200"
                            >
                                Ajustar fase Experiencia
                            </button>
                        @endif
                    </div>

                    {{-- Caja de mensaje --}}
                    <form wire:submit.prevent="sendChatMessage" class="flex items-center gap-2 border-t border-gray-200 p-3 dark:border-gray-700">
                        <input
                            type="text"
                            wire:model="chatInput"
                            placeholder="{{ $plan->stage === 'awaiting_scope' ? 'Ej. Planifica de la página 10 a la 25 o la Unidad 1…' : 'Escribe tu respuesta, aprobación o refutación…' }}"
                            class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 focus:border-primary-500 focus:outline-none dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        />
                        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="sendChatMessage">
                            Enviar
                        </x-filament::button>
                    </form>
                </div>

                {{-- Columna derecha: Contexto del libro + Plan ERCA / JSON --}}
                <div class="flex flex-col rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900/60 lg:col-span-5" style="max-height: 66vh; overflow-y: auto;">
                    <div class="mb-3 flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                            {{ $planJson ? 'Planificación ERCA (v' . $plan->version . ')' : 'Índice y contexto del libro' }}
                        </h3>
                        @if ($planJson)
                            <button
                                type="button"
                                wire:click="$toggle('showJsonTab')"
                                class="rounded-md border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                            >
                                {{ $showJsonTab ? 'Ver fases ERCA' : 'Ver JSON' }}
                            </button>
                        @endif
                    </div>

                    @if ($planJson && $showJsonTab)
                        <pre class="overflow-x-auto rounded-lg bg-slate-900 p-3 text-xs leading-relaxed text-slate-100">{{ json_encode($planJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    @elseif ($planJson)
                        <div class="space-y-3 text-xs">
                            <div class="rounded-lg bg-white p-3 shadow-sm dark:bg-gray-800">
                                <div class="font-semibold text-gray-900 dark:text-white">{{ $planJson['title'] ?? $plan->title }}</div>
                                <div class="mt-1 text-gray-600 dark:text-gray-300">
                                    {{ $planJson['scope_label'] ?? '' }} · {{ $planJson['estimated_duration'] ?? '' }}
                                </div>
                                @if (! empty($planJson['learning_objectives']))
                                    <ul class="mt-2 list-disc space-y-0.5 pl-4 text-gray-700 dark:text-gray-300">
                                        @foreach ($planJson['learning_objectives'] as $obj)
                                            <li>{{ $obj }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>

                            @foreach ($planJson['phases'] ?? [] as $phase)
                                <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                                    <div class="flex items-center justify-between">
                                        <span class="font-semibold text-primary-700 dark:text-primary-300">{{ $phase['phase'] ?? '' }}</span>
                                        <span class="text-[11px] text-gray-500">{{ $phase['duration_minutes'] ?? 15 }} min</span>
                                    </div>
                                    <p class="mt-1 text-gray-700 dark:text-gray-300">{{ $phase['objective'] ?? '' }}</p>
                                    @if (! empty($phase['activities']))
                                        <ul class="mt-1.5 list-disc space-y-0.5 pl-4 text-gray-600 dark:text-gray-400">
                                            @foreach ($phase['activities'] as $act)
                                                <li>{{ $act }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    @if (! empty($phase['evidence']))
                                        <div class="mt-1.5 text-[11px] text-gray-500 dark:text-gray-400">
                                            <strong>Evidencia:</strong> {{ $phase['evidence'] }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach

                            @if (! empty($planJson['assessment_strategy']))
                                <div class="rounded-lg bg-emerald-50 p-3 text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">
                                    <strong>Evaluación:</strong> {{ $planJson['assessment_strategy'] }}
                                </div>
                            @endif
                        </div>
                    @else
                        @if ($plan->scope_summary)
                            <div class="mb-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                <div class="mb-1 font-semibold">Resumen del tramo actual</div>
                                <div class="whitespace-pre-line">{{ $plan->scope_summary }}</div>
                            </div>
                        @endif

                        @if ($sections !== [])
                            <div class="space-y-1.5">
                                <div class="text-xs font-medium text-gray-600 dark:text-gray-400">
                                    Haz clic en una unidad para elegirla en el chat:
                                </div>
                                @foreach ($sections as $sec)
                                    <button
                                        type="button"
                                        wire:click="useQuickPrompt('Quiero trabajar la sección {{ addslashes($sec['title']) }} (páginas {{ $sec['page_start'] }} a {{ $sec['page_end'] }})')"
                                        wire:loading.attr="disabled"
                                        class="flex w-full items-center justify-between rounded-lg border border-gray-200 bg-white px-3 py-2 text-left text-xs hover:border-primary-400 dark:border-gray-700 dark:bg-gray-800"
                                    >
                                        <span class="truncate font-medium text-gray-800 dark:text-gray-200">{{ $sec['title'] }}</span>
                                        <span class="ml-2 shrink-0 text-[11px] text-gray-500">págs. {{ $sec['page_start'] }}–{{ $sec['page_end'] }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @else
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Este libro no tiene unidades detectadas automáticamente. Escribe en el chat un rango de páginas (por ejemplo, «de la página 1 a la 10»).
                            </p>
                        @endif
                    @endif
                </div>
            </div>
        @endif
    </x-filament::modal>
</x-filament-panels::page>
