<x-filament-panels::page>
    <style>
        .sp-modal-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 1rem;
            min-height: 68vh;
        }
        @media (min-width: 960px) {
            .sp-modal-grid {
                grid-template-columns: 5fr 7fr;
                align-items: stretch;
            }
        }
        .sp-panel {
            display: flex;
            flex-direction: column;
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            background: #ffffff;
            overflow: hidden;
            height: 68vh;
        }
        .dark .sp-panel {
            border-color: #334155;
            background: #0f172a;
        }
        .sp-panel-sidebar {
            background: #f8fafc;
        }
        .dark .sp-panel-sidebar {
            background: #111827;
        }
        .sp-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.8rem;
            color: #475569;
            flex-shrink: 0;
        }
        .dark .sp-panel-header {
            border-color: #334155;
            color: #cbd5e1;
        }
        .sp-scroll-area {
            flex: 1 1 auto;
            overflow-y: auto;
            padding: 1rem;
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }
        .sp-bubble-row {
            display: flex;
            width: 100%;
        }
        .sp-bubble-row.is-user {
            justify-content: flex-end;
        }
        .sp-bubble-row.is-assistant {
            justify-content: flex-start;
        }
        .sp-bubble {
            max-width: 86%;
            padding: 0.65rem 0.9rem;
            border-radius: 1rem;
            font-size: 0.875rem;
            line-height: 1.5;
            box-shadow: 0 1px 2px rgba(15, 23, 42, 0.06);
            white-space: pre-line;
        }
        .sp-bubble.is-user {
            background: #0d9488;
            color: #ffffff;
            border-bottom-right-radius: 0.25rem;
        }
        .sp-bubble.is-assistant {
            background: #f1f5f9;
            color: #0f172a;
            border-bottom-left-radius: 0.25rem;
        }
        .dark .sp-bubble.is-assistant {
            background: #1e293b;
            color: #f1f5f9;
        }
        .sp-bubble-author {
            font-size: 0.7rem;
            font-weight: 700;
            opacity: 0.8;
            margin-bottom: 0.25rem;
        }
        .sp-quick-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            padding: 0.6rem 1rem;
            border-top: 1px solid #e2e8f0;
            background: #f8fafc;
            flex-shrink: 0;
        }
        .dark .sp-quick-bar {
            border-color: #334155;
            background: #0b1220;
        }
        .sp-btn-approve {
            background: #059669;
            color: #ffffff;
            border: none;
            border-radius: 0.5rem;
            padding: 0.45rem 0.8rem;
            font-size: 0.78rem;
            font-weight: 600;
            cursor: pointer;
        }
        .sp-btn-approve:hover {
            background: #047857;
        }
        .sp-btn-refute {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #f59e0b;
            border-radius: 0.5rem;
            padding: 0.45rem 0.8rem;
            font-size: 0.78rem;
            font-weight: 600;
            cursor: pointer;
        }
        .sp-btn-refute:hover {
            background: #fde68a;
        }
        .sp-btn-neutral {
            background: #e2e8f0;
            color: #1e293b;
            border: 1px solid #cbd5e1;
            border-radius: 0.5rem;
            padding: 0.4rem 0.75rem;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
        }
        .sp-btn-neutral:hover {
            background: #cbd5e1;
        }
        .dark .sp-btn-neutral {
            background: #1e293b;
            color: #e2e8f0;
            border-color: #475569;
        }
        .sp-unit-btn {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            width: 100%;
            text-align: left;
            padding: 0.55rem 0.75rem;
            border-radius: 0.5rem;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            font-size: 0.78rem;
            color: #1e293b;
            cursor: pointer;
            transition: border-color 0.15s, background 0.15s;
        }
        .sp-unit-btn:hover {
            border-color: #0d9488;
            background: #f0fdfa;
        }
        .dark .sp-unit-btn {
            background: #1e293b;
            border-color: #334155;
            color: #e2e8f0;
        }
        .dark .sp-unit-btn:hover {
            border-color: #14b8a6;
            background: #134e4a;
        }
        .sp-chat-form {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.75rem 1rem;
            border-top: 1px solid #e2e8f0;
            background: #ffffff;
            flex-shrink: 0;
        }
        .dark .sp-chat-form {
            border-color: #334155;
            background: #0f172a;
        }
        .sp-chat-input {
            flex: 1 1 auto;
            border: 1px solid #cbd5e1;
            border-radius: 0.5rem;
            padding: 0.55rem 0.75rem;
            font-size: 0.875rem;
            background: #ffffff;
            color: #0f172a;
        }
        .dark .sp-chat-input {
            background: #1e293b;
            border-color: #475569;
            color: #f8fafc;
        }
        .sp-summary-box {
            border: 1px solid #f59e0b;
            background: #fffbeb;
            color: #78350f;
            border-radius: 0.5rem;
            padding: 0.75rem;
            font-size: 0.78rem;
            line-height: 1.45;
        }
        .dark .sp-summary-box {
            background: rgba(120, 53, 15, 0.25);
            color: #fde68a;
        }
        .sp-phase-card {
            border: 1px solid #e2e8f0;
            background: #ffffff;
            border-radius: 0.5rem;
            padding: 0.75rem;
            font-size: 0.78rem;
        }
        .dark .sp-phase-card {
            border-color: #334155;
            background: #1e293b;
        }
    </style>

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
                $generatedDocs = $plan->messages
                    ->filter(fn ($m) => is_array($m->meta['document'] ?? null))
                    ->values();
                $stageLabel = match ($plan->stage) {
                    'plan_generated' => 'Plan ERCA generado · v' . $plan->version,
                    'awaiting_summary_approval' => 'Validando resumen del tramo',
                    default => 'Esperando páginas o unidad',
                };
            @endphp

            <x-slot name="heading">
                <div style="display:flex;flex-wrap:wrap;align-items:center;gap:0.5rem;">
                    <span style="font-weight:700;">{{ $plan->title }}</span>
                    <span style="background:#ccfbf1;color:#115e59;padding:0.15rem 0.5rem;border-radius:0.375rem;font-size:0.75rem;font-weight:700;">
                        {{ strtoupper($plan->methodology) }}
                    </span>
                    <span style="background:#f1f5f9;color:#334155;padding:0.15rem 0.5rem;border-radius:0.375rem;font-size:0.75rem;font-weight:600;">
                        {{ $stageLabel }}
                    </span>
                </div>
            </x-slot>

            <div class="sp-modal-grid">
                {{-- COLUMNA IZQUIERDA: Índice del libro + Pestañas Plan ERCA / JSON --}}
                <div class="sp-panel sp-panel-sidebar">
                    <div class="sp-panel-header">
                        <div style="display:flex;gap:0.35rem;flex-wrap:wrap;">
                            <button
                                type="button"
                                wire:click="$set('sidebarTab', 'index')"
                                class="sp-btn-neutral"
                                style="{{ $sidebarTab === 'index' ? 'background:#0d9488;color:#ffffff;border-color:#0d9488;' : '' }}"
                            >
                                Índice ({{ count($sections) }})
                            </button>
                            @if ($planJson)
                                <button
                                    type="button"
                                    wire:click="$set('sidebarTab', 'plan')"
                                    class="sp-btn-neutral"
                                    style="{{ $sidebarTab === 'plan' ? 'background:#0d9488;color:#ffffff;border-color:#0d9488;' : '' }}"
                                >
                                    Plan ERCA v{{ $plan->version }}
                                </button>
                                <button
                                    type="button"
                                    wire:click="$set('sidebarTab', 'json')"
                                    class="sp-btn-neutral"
                                    style="{{ $sidebarTab === 'json' ? 'background:#0d9488;color:#ffffff;border-color:#0d9488;' : '' }}"
                                >
                                    JSON
                                </button>
                            @endif
                            @if ($generatedDocs->isNotEmpty())
                                <button
                                    type="button"
                                    wire:click="$set('sidebarTab', 'docs')"
                                    class="sp-btn-neutral"
                                    style="{{ $sidebarTab === 'docs' ? 'background:#0d9488;color:#ffffff;border-color:#0d9488;' : '' }}"
                                >
                                    Documentos ({{ $generatedDocs->count() }})
                                </button>
                            @endif
                        </div>
                    </div>

                    <div class="sp-scroll-area">
                        @if ($generatedDocs->isNotEmpty() && $sidebarTab === 'docs')
                            @foreach ($generatedDocs as $docMsg)
                                @php
                                    $doc = $docMsg->meta['document'];
                                    $docKind = (string) ($doc['document_kind'] ?? 'study_plan_doc');
                                    $hasAnswers = in_array($docKind, ['exam', 'worksheet'], true);
                                @endphp
                                <div class="sp-phase-card">
                                    <div style="font-weight:700;font-size:0.84rem;">{{ $doc['title'] ?? 'Documento Word generado' }}</div>
                                    <div style="margin-top:0.2rem;opacity:0.75;font-size:0.73rem;">
                                        {{ \App\Services\StudyPlanDocumentExporter::KIND_LABELS[$docKind] ?? 'Documento Word' }}
                                        @if (! empty($doc['table_rows'])) · Cuadrícula {{ count($doc['table_rows']) }} filas @endif
                                        @if (! empty($doc['sections'])) · {{ count($doc['sections']) }} secciones @endif
                                    </div>
                                    <div style="display:flex;flex-wrap:wrap;gap:0.4rem;margin-top:0.55rem;">
                                        <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $docMsg->id]) }}" target="_blank" class="sp-btn-approve" style="text-decoration:none;font-size:0.72rem;padding:0.32rem 0.65rem;">Descargar Word (.docx)</a>
                                        @if ($hasAnswers)
                                            <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $docMsg->id, 'answers' => 1]) }}" target="_blank" class="sp-btn-refute" style="text-decoration:none;font-size:0.72rem;padding:0.32rem 0.65rem;">Word con clave</a>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        @elseif ($planJson && $sidebarTab === 'json')
                            <pre style="margin:0;overflow:auto;border-radius:0.5rem;background:#0f172a;color:#e2e8f0;padding:0.85rem;font-size:0.75rem;line-height:1.5;">{{ json_encode($planJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        @elseif ($planJson && $sidebarTab === 'plan')
                            <div class="sp-phase-card">
                                <div style="font-weight:700;font-size:0.85rem;">{{ $planJson['title'] ?? $plan->title }}</div>
                                <div style="margin-top:0.25rem;opacity:0.8;">
                                    {{ $planJson['subject_area'] ?? '' }} {{ ! empty($planJson['estimated_duration']) ? '· ' . $planJson['estimated_duration'] : '' }}
                                </div>
                                @if (! empty($planJson['learning_objectives']))
                                    <p style="margin:0.5rem 0 0 0;line-height:1.5;">
                                        {{ is_array($planJson['learning_objectives']) ? implode(' ', $planJson['learning_objectives']) : $planJson['learning_objectives'] }}
                                    </p>
                                @endif
                            </div>

                            @foreach ($planJson['phases'] ?? [] as $phase)
                                @php
                                    $devText = $phase['development'] ?? (is_array($phase['activities'] ?? null) ? implode(' ', $phase['activities']) : '');
                                    $resText = ! empty($phase['resources'])
                                        ? (is_array($phase['resources']) ? implode(', ', $phase['resources']) : (string) $phase['resources'])
                                        : '';
                                @endphp
                                <div class="sp-phase-card">
                                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.4rem;">
                                        <span style="font-weight:700;color:#0f766e;font-size:0.84rem;">{{ $phase['phase'] ?? '' }}</span>
                                        <span style="font-size:0.72rem;opacity:0.75;">{{ $phase['duration_minutes'] ?? 15 }} min</span>
                                    </div>
                                    @if (! empty($phase['objective']))
                                        <p style="margin:0 0 0.4rem 0;line-height:1.45;"><strong>Objetivo:</strong> {{ $phase['objective'] }}</p>
                                    @endif
                                    @if (! empty($phase['teacher_script']))
                                        <p style="margin:0 0 0.4rem 0;line-height:1.45;"><strong>Guion docente:</strong> {{ $phase['teacher_script'] }}</p>
                                    @endif
                                    @if (! empty($phase['teacher_explanation']))
                                        <p style="margin:0 0 0.4rem 0;line-height:1.45;"><strong>Explicación:</strong> {{ $phase['teacher_explanation'] }}</p>
                                    @endif
                                    @if (! empty($phase['worked_example']))
                                        <div style="margin:0 0 0.45rem 0;background:#f0fdfa;border-left:3px solid #0f766e;padding:0.4rem 0.55rem;line-height:1.45;">
                                            <strong>Ejemplo resuelto:</strong> {{ $phase['worked_example'] }}
                                        </div>
                                    @endif
                                    @if ($devText !== '')
                                        <p style="margin:0 0 0.35rem 0;line-height:1.45;"><strong>Actividades:</strong> {{ $devText }}</p>
                                    @endif
                                    @if ($resText !== '')
                                        <p style="margin:0;opacity:0.78;line-height:1.4;"><strong>Recursos:</strong> {{ $resText }}</p>
                                    @endif
                                </div>
                            @endforeach

                            @if (! empty($planJson['assessment_strategy']))
                                <div style="border-radius:0.5rem;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:0.75rem;font-size:0.78rem;">
                                    <strong>Evaluación:</strong> {{ $planJson['assessment_strategy'] }}
                                </div>
                            @endif
                        @else
                            @if ($plan->scope_summary)
                                <div class="sp-summary-box">
                                    <div style="font-weight:700;margin-bottom:0.25rem;">Resumen del tramo actual</div>
                                    <div style="white-space:pre-line;">{{ $plan->scope_summary }}</div>
                                </div>
                            @endif

                            @if ($sections !== [])
                                <div style="font-size:0.75rem;font-weight:600;opacity:0.75;">
                                    Haz clic en una unidad para trabajarla en el chat:
                                </div>
                                @foreach ($sections as $sec)
                                    <button
                                        type="button"
                                        wire:click="useQuickPrompt('Quiero trabajar la sección {{ addslashes($sec['title']) }} (páginas {{ $sec['page_start'] }} a {{ $sec['page_end'] }})')"
                                        wire:loading.attr="disabled"
                                        class="sp-unit-btn"
                                    >
                                        <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:500;">{{ $sec['title'] }}</span>
                                        <span style="flex-shrink:0;font-size:0.72rem;opacity:0.7;">págs. {{ $sec['page_start'] }}–{{ $sec['page_end'] }}</span>
                                    </button>
                                @endforeach
                            @else
                                <p style="font-size:0.8rem;opacity:0.75;">
                                    Este libro no tiene unidades detectadas automáticamente. Escribe en el chat un rango de páginas (por ejemplo, «de la página 1 a la 10»).
                                </p>
                            @endif
                        @endif
                    </div>
                </div>

                {{-- COLUMNA DERECHA: Chat conversacional sobre el libro --}}
                <div class="sp-panel">
                    <div class="sp-panel-header">
                        <span><strong>Libro:</strong> {{ $plan->material?->title ?? '—' }}</span>
                        <span><strong>Hilo:</strong> <code>{{ \Illuminate\Support\Str::limit($plan->thread_id, 22) }}</code></span>
                    </div>

                    <div
                        class="sp-scroll-area"
                        data-msg-count="{{ $plan->messages->count() }}"
                        x-data="{ scrollBottom() { this.$nextTick(() => { this.$el.scrollTop = this.$el.scrollHeight; }); } }"
                        x-init="scrollBottom(); new MutationObserver(() => scrollBottom()).observe($el, { childList: true, subtree: true });"
                    >
                        @foreach ($plan->messages as $msg)
                            <div class="sp-bubble-row {{ $msg->role === 'user' ? 'is-user' : 'is-assistant' }}">
                                <div class="sp-bubble {{ $msg->role === 'user' ? 'is-user' : 'is-assistant' }}">
                                    <div class="sp-bubble-author">
                                        {{ $msg->role === 'user' ? 'Docente' : 'Asistente Educa IA' }}
                                    </div>
                                    <div>{{ $msg->content }}</div>
                                    @if ($msg->role === 'assistant' && is_array($msg->meta['document'] ?? null))
                                        @php
                                            $bubbleDocKind = (string) ($msg->meta['document']['document_kind'] ?? 'study_plan_doc');
                                            $bubbleHasAnswers = in_array($bubbleDocKind, ['exam', 'worksheet'], true);
                                        @endphp
                                        <div style="display:flex;flex-wrap:wrap;gap:0.45rem;margin-top:0.65rem;padding-top:0.55rem;border-top:1px solid rgba(148,163,184,0.3);">
                                            <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $msg->id]) }}" target="_blank" class="sp-btn-approve" style="text-decoration:none;font-size:0.74rem;padding:0.35rem 0.7rem;">
                                                Descargar Word (.docx)
                                            </a>
                                            @if ($bubbleHasAnswers)
                                                <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $msg->id, 'answers' => 1]) }}" target="_blank" class="sp-btn-refute" style="text-decoration:none;font-size:0.74rem;padding:0.35rem 0.7rem;">
                                                    Word con clave docente
                                                </a>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach

                        <div wire:loading wire:target="sendChatMessage,useQuickPrompt" class="sp-bubble-row is-assistant">
                            <div class="sp-bubble is-assistant" style="font-size:0.78rem;opacity:0.8;">
                                Procesando con el agente de planificación…
                            </div>
                        </div>
                    </div>

                    {{-- Acciones rápidas según la etapa --}}
                    @if ($plan->stage === 'awaiting_summary_approval' || $plan->stage === 'plan_generated')
                        <div class="sp-quick-bar">
                            @if ($plan->stage === 'awaiting_summary_approval')
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('Sí, me parece bien el resumen. Genera la planificación con metodología ERCA.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-approve"
                                >
                                    Aprobar resumen y generar plan ERCA
                                </button>
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('No me parece del todo, quiero ajustar el enfoque del resumen.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-refute"
                                >
                                    Refutar resumen
                                </button>
                            @elseif ($plan->stage === 'plan_generated')
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('Estoy de acuerdo con el ERCA. Genera el documento en Word con tabla del plan de estudio.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-approve"
                                >
                                    Aprobar y generar Plan en Word (.docx)
                                </button>
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('Genera un taller o prueba en Word (.docx) para los estudiantes basado en esta planificación.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-approve"
                                    style="background:#0f766e;"
                                >
                                    Generar taller / prueba (Word)
                                </button>
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('Ajusta la fase de Experiencia para que sea una actividad grupal práctica de 15 minutos.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-neutral"
                                >
                                    Ajustar fase Experiencia
                                </button>
                                <button
                                    type="button"
                                    wire:click="useQuickPrompt('Quiero trabajar otra unidad o rango de páginas del libro.')"
                                    wire:loading.attr="disabled"
                                    class="sp-btn-neutral"
                                >
                                    Cambiar de unidad
                                </button>
                            @endif
                        </div>
                    @endif

                    @if ($plan->command_id)
                        <div wire:poll.3s role="status">Preparando respuesta… Puedes cerrar y volver al chat.</div>
                    @elseif ($plan->agent_status === 'failed' && $plan->stage === 'preparing')
                        <div role="alert">No se pudo preparar el resumen. Crea otra sesión para reintentarlo.</div>
                    @else
                    @if ($plan->agent_status === 'failed')
                        <div role="alert">No se pudo procesar el mensaje. Vuelve a enviarlo.</div>
                    @endif
                    <div style="padding:.5rem .75rem;display:flex;flex-wrap:wrap;gap:.6rem;align-items:center">
                        <label class="text-sm font-medium cursor-pointer text-primary-600">
                            + Adjuntar imágenes
                            <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="sr-only" wire:model="chatImages">
                        </label>
                        <small>Hasta 4 · 2 MB por imagen · JPG, PNG o WebP</small>
                        <span wire:loading wire:target="chatImages">Subiendo…</span>
                        @foreach ($chatImages as $i => $photo)
                            @if ($photo instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile)
                                <button type="button" wire:click="removeChatImage({{ $i }})" aria-label="Quitar imagen {{ $i+1 }}">
                                    @if ($photo->isPreviewable() && in_array($photo->getMimeType(), ['image/jpeg','image/png','image/webp'], true))
                                        <img src="{{ $photo->temporaryUrl() }}" alt="" style="height:48px;width:48px;object-fit:cover;border-radius:6px">
                                    @endif
                                    Quitar ×
                                </button>
                            @endif
                        @endforeach
                        @error('chatImages') <span role="alert">{{ $message }}</span> @enderror
                        @error('chatImages.*') <span role="alert">{{ $message }}</span> @enderror
                    </div>
                    <form wire:submit.prevent="sendChatMessage" class="sp-chat-form">
                        <input
                            type="text"
                            wire:model="chatInput"
                            placeholder="{{ $plan->stage === 'awaiting_scope' ? 'Ej. Planifica de la página 10 a la 25 o elige una unidad a la izquierda…' : 'Escribe tu respuesta, aprobación o refutación…' }}"
                            class="sp-chat-input"
                        />
                        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="sendChatMessage,chatImages">
                            Enviar
                        </x-filament::button>
                    </form>
                    @endif
                </div>
            </div>
        @endif
    </x-filament::modal>
</x-filament-panels::page>
