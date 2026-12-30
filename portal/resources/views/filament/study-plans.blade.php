<x-filament-panels::page>
    <style>
        .sp-tokens,
        .sp-tokens [x-cloak] {
            display: none !important;
        }
        .sp-head-wrap {
            --sp-surface: #ffffff;
            --sp-surface-subtle: #f8fafc;
            --sp-surface-muted: #f1f5f9;
            --sp-border: #e2e8f0;
            --sp-border-strong: #cbd5e1;
            --sp-ink: #1f2937;
            --sp-ink-muted: #64748b;
            --sp-accent: #0d9488;
            --sp-accent-hover: #0f766e;
            --sp-accent-tint: rgba(13, 148, 136, 0.09);
            --sp-accent-border: rgba(13, 148, 136, 0.28);
            --sp-accent-ink: #115e59;
            --sp-warn-tint: rgba(217, 119, 6, 0.09);
            --sp-warn-border: rgba(217, 119, 6, 0.32);
            --sp-warn-ink: #92400e;
            --sp-danger-tint: rgba(220, 38, 38, 0.08);
            --sp-danger-border: rgba(220, 38, 38, 0.30);
            --sp-danger-ink: #b91c1c;
            --sp-radius: 8px;
            --sp-gap: 16px;
        }
        .dark .sp-tokens,
        .dark .sp-head-wrap {
            --sp-surface: #111827;
            --sp-surface-subtle: #0b1120;
            --sp-surface-muted: #1e293b;
            --sp-border: #1f2937;
            --sp-border-strong: #334155;
            --sp-ink: #f3f4f6;
            --sp-ink-muted: #9ca3af;
            --sp-accent: #14b8a6;
            --sp-accent-hover: #0d9488;
            --sp-accent-tint: rgba(20, 184, 166, 0.12);
            --sp-accent-border: rgba(20, 184, 166, 0.32);
            --sp-accent-ink: #5eead4;
            --sp-warn-tint: rgba(245, 158, 11, 0.13);
            --sp-warn-border: rgba(245, 158, 11, 0.35);
            --sp-warn-ink: #fcd34d;
            --sp-danger-tint: rgba(239, 68, 68, 0.14);
            --sp-danger-border: rgba(239, 68, 68, 0.38);
            --sp-danger-ink: #fca5a5;
        }
        .sp-tokens [x-cloak] {
            display: none !important;
        }
        .sp-head-wrap {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }
        .sp-head-title {
            font-weight: 700;
            letter-spacing: -0.015em;
            color: var(--sp-ink);
        }
        .sp-badge {
            display: inline-flex;
            align-items: center;
            padding: 3px 9px;
            border-radius: var(--sp-radius);
            font-size: 0.73rem;
            font-weight: 600;
            letter-spacing: 0.02em;
            border: 1px solid var(--sp-border);
            background: var(--sp-surface-muted);
            color: var(--sp-ink-muted);
            font-variant-numeric: tabular-nums;
        }
        .sp-badge-accent {
            border-color: var(--sp-accent-border);
            background: var(--sp-accent-tint);
            color: var(--sp-accent-ink);
        }
        .sp-modal-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: var(--sp-gap);
            min-height: 540px;
            color: var(--sp-ink);
        }
        @media (min-width: 1024px) {
            .sp-modal-grid {
                grid-template-columns: 7fr 5fr;
                align-items: stretch;
            }
        }
        .sp-panel {
            display: flex;
            flex-direction: column;
            border: 1px solid var(--sp-border);
            border-radius: var(--sp-radius);
            background: var(--sp-surface);
            overflow: hidden;
            height: min(74vh, 720px);
            min-height: 520px;
        }
        .sp-panel-canvas {
            background: var(--sp-surface-subtle);
        }
        .sp-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 16px;
            border-bottom: 1px solid var(--sp-border);
            background: var(--sp-surface);
            font-size: 0.8rem;
            color: var(--sp-ink-muted);
            flex-shrink: 0;
        }
        .sp-panel-header strong {
            color: var(--sp-ink);
            font-weight: 600;
        }
        .sp-scroll-area {
            flex: 1 1 auto;
            overflow-y: auto;
            padding: 16px;
            display: flex;
            flex-direction: column;
            gap: var(--sp-gap);
        }
        .sp-card {
            border: 1px solid var(--sp-border);
            background: var(--sp-surface);
            border-radius: var(--sp-radius);
            padding: 16px;
            font-size: 0.82rem;
            line-height: 1.55;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
            transition: border-color 200ms ease-out, transform 200ms ease-out, box-shadow 200ms ease-out;
        }
        .sp-erca-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: var(--sp-gap);
        }
        @media (min-width: 640px) {
            .sp-erca-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        .sp-erca-cell {
            display: flex;
            flex-direction: column;
            gap: 10px;
            border: 1px solid var(--sp-border);
            background: var(--sp-surface);
            border-radius: var(--sp-radius);
            padding: 16px;
            font-size: 0.8rem;
            line-height: 1.5;
            transition: border-color 200ms ease-out, transform 200ms ease-out, box-shadow 200ms ease-out;
        }
        .sp-erca-cell:hover {
            border-color: var(--sp-border-strong);
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.06);
        }
        .sp-cell-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding-bottom: 8px;
            border-bottom: 1px solid var(--sp-border);
        }
        .sp-cell-title {
            font-weight: 700;
            font-size: 0.84rem;
            color: var(--sp-accent-ink);
            letter-spacing: -0.01em;
        }
        .sp-micro-label {
            display: block;
            font-size: 0.68rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.045em;
            color: var(--sp-ink-muted);
            margin-bottom: 2px;
        }
        .sp-example-box {
            border-left: 2px solid var(--sp-accent);
            background: var(--sp-accent-tint);
            border-radius: 0 var(--sp-radius) var(--sp-radius) 0;
            padding: 8px 10px;
            color: var(--sp-ink);
        }
        .sp-doc-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            border: 1px solid var(--sp-accent-border);
            background: var(--sp-accent-tint);
            border-radius: var(--sp-radius);
            padding: 12px 16px;
        }
        .sp-summary-box {
            border: 1px solid var(--sp-warn-border);
            background: var(--sp-warn-tint);
            color: var(--sp-warn-ink);
            border-radius: var(--sp-radius);
            padding: 12px 16px;
            font-size: 0.8rem;
            line-height: 1.5;
        }
        .sp-btn-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            background: var(--sp-accent);
            color: #ffffff;
            border: 1px solid transparent;
            border-radius: var(--sp-radius);
            padding: 8px 14px;
            font-size: 0.78rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 200ms ease-out, transform 150ms ease-out, opacity 200ms ease-out;
        }
        .sp-btn-primary:hover:not(:disabled) {
            background: var(--sp-accent-hover);
        }
        .sp-btn-primary:active:not(:disabled) {
            transform: translateY(-1px);
        }
        .sp-btn-primary:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        .sp-btn-outline {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            background: transparent;
            color: var(--sp-ink);
            border: 1px solid var(--sp-border-strong);
            border-radius: var(--sp-radius);
            padding: 7px 12px;
            font-size: 0.76rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 200ms ease-out, border-color 200ms ease-out;
        }
        .sp-btn-outline:hover {
            background: var(--sp-surface-muted);
        }
        .sp-index-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 8px;
        }
        .sp-index-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 8px 12px;
            border-radius: var(--sp-radius);
            border: 1px solid var(--sp-border);
            background: var(--sp-surface);
            font-size: 0.77rem;
            color: var(--sp-ink);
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
            max-width: 88%;
            padding: 12px 14px;
            border-radius: var(--sp-radius);
            font-size: 0.86rem;
            line-height: 1.55;
            white-space: pre-line;
        }
        .sp-bubble.is-user {
            background: var(--sp-accent);
            color: #ffffff;
            border-bottom-right-radius: 2px;
        }
        .sp-bubble.is-assistant {
            background: var(--sp-surface-muted);
            color: var(--sp-ink);
            border: 1px solid var(--sp-border);
            border-bottom-left-radius: 2px;
        }
        .sp-bubble-author {
            font-size: 0.68rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            opacity: 0.75;
            margin-bottom: 4px;
        }
        .sp-inline-doc-links {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
            padding-top: 10px;
            border-top: 1px solid var(--sp-border-strong);
        }
        @keyframes sp-shimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }
        .sp-skeleton-bar {
            height: 10px;
            border-radius: 4px;
            background: linear-gradient(90deg, var(--sp-border) 25%, var(--sp-border-strong) 50%, var(--sp-border) 75%);
            background-size: 200% 100%;
            animation: sp-shimmer 1.5s ease-in-out infinite;
        }
        .sp-composer-wrap {
            padding: 12px 16px;
            border-top: 1px solid var(--sp-border);
            background: var(--sp-surface);
            flex-shrink: 0;
        }
        .sp-composer {
            display: flex;
            flex-direction: column;
            gap: 8px;
            border: 1px solid var(--sp-border-strong);
            border-radius: var(--sp-radius);
            background: var(--sp-surface-subtle);
            padding: 8px;
            transition: border-color 200ms ease-out, box-shadow 200ms ease-out, background-color 200ms ease-out;
        }
        .sp-composer:focus-within {
            border-color: var(--sp-accent);
            box-shadow: 0 0 0 2px var(--sp-accent-tint);
            background: var(--sp-surface);
        }
        .sp-composer.is-dragging {
            border-color: var(--sp-accent);
            background: var(--sp-accent-tint);
        }
        .sp-composer.is-locked {
            opacity: 0.68;
            background: var(--sp-surface-muted);
        }
        .sp-thumbs-row {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            padding: 2px 4px 4px;
        }
        .sp-thumb-chip {
            position: relative;
            width: 44px;
            height: 44px;
            border-radius: 6px;
            overflow: hidden;
            border: 1px solid var(--sp-border-strong);
            background: var(--sp-surface);
            flex-shrink: 0;
        }
        .sp-thumb-chip img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .sp-thumb-remove {
            position: absolute;
            top: 2px;
            right: 2px;
            width: 18px;
            height: 18px;
            border-radius: 4px;
            border: none;
            background: rgba(15, 23, 42, 0.78);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            padding: 0;
            line-height: 1;
        }
        .sp-composer-row {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .sp-icon-trigger {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            border-radius: 6px;
            color: var(--sp-ink-muted);
            cursor: pointer;
            flex-shrink: 0;
            transition: background-color 200ms ease-out, color 200ms ease-out;
        }
        .sp-icon-trigger:hover {
            background: var(--sp-surface-muted);
            color: var(--sp-ink);
        }
        .sp-icon-trigger.is-disabled {
            pointer-events: none;
            opacity: 0.45;
        }
        .sp-chat-input {
            flex: 1 1 auto;
            min-width: 0;
            border: none;
            outline: none;
            box-shadow: none;
            background: transparent;
            padding: 6px 4px;
            font-size: 0.875rem;
            color: var(--sp-ink);
        }
        .sp-chat-input::placeholder {
            color: var(--sp-ink-muted);
        }
        .sp-chat-input:disabled {
            cursor: not-allowed;
        }
        .sp-alert-error {
            margin-top: 8px;
            padding: 8px 10px;
            border-radius: var(--sp-radius);
            border: 1px solid var(--sp-danger-border);
            background: var(--sp-danger-tint);
            color: var(--sp-danger-ink);
            font-size: 0.76rem;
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
                $isServerBusy = (bool) $plan->command_id;
                $hasAttachedImages = count($chatImages) > 0;
                $generatedDocs = $plan->messages
                    ->filter(fn ($m) => is_array($m->meta['document'] ?? null))
                    ->values();
                $stageLabel = match ($plan->stage) {
                    'plan_generated' => 'Plan ERCA · v' . $plan->version,
                    'awaiting_summary_approval' => 'Validando resumen',
                    default => 'Selección de alcance',
                };
                $ercaBlueprint = [
                    ['num' => '01', 'name' => 'Experiencia', 'desc' => 'Activación de saberes previos y vivencias cercanas al estudiante.'],
                    ['num' => '02', 'name' => 'Reflexión', 'desc' => 'Preguntas guía para cuestionar, relacionar y analizar la experiencia.'],
                    ['num' => '03', 'name' => 'Conceptualización', 'desc' => 'Explicación estructurada del concepto y ejemplo resuelto paso a paso.'],
                    ['num' => '04', 'name' => 'Aplicación', 'desc' => 'Práctica guiada y transferencia del aprendizaje en el aula.'],
                ];
            @endphp

            <x-slot name="heading">
                <div class="sp-head-wrap">
                    <span class="sp-head-title">{{ $plan->title }}</span>
                    <span class="sp-badge sp-badge-accent">{{ strtoupper($plan->methodology) }}</span>
                    <span class="sp-badge">{{ $stageLabel }}</span>
                </div>
            </x-slot>

            <div class="sp-tokens sp-modal-grid">
                {{-- LIENZO IZQUIERDO: Cuadrícula modular ERCA 2x2 --}}
                <div class="sp-panel sp-panel-canvas">
                    <div class="sp-panel-header">
                        <span><strong>Diseño metodológico ERCA</strong>{{ $plan->version > 0 ? ' · v' . $plan->version : '' }}</span>
                        <span class="sp-badge">
                            @if ($plan->page_start)
                                Págs. {{ $plan->page_start }}–{{ $plan->page_end ?? $plan->page_start }}
                            @else
                                4 fases
                            @endif
                        </span>
                    </div>

                    <div class="sp-scroll-area">
                        @if ($generatedDocs->isNotEmpty())
                            @foreach ($generatedDocs as $docMsg)
                                @php
                                    $doc = $docMsg->meta['document'];
                                    $docKind = (string) ($doc['document_kind'] ?? 'study_plan_doc');
                                    $hasAnswers = in_array($docKind, ['exam', 'worksheet'], true);
                                @endphp
                                <div class="sp-doc-bar">
                                    <div style="min-width:0;flex:1 1 200px;">
                                        <div style="font-weight:700;font-size:0.83rem;color:var(--sp-ink);">{{ $doc['title'] ?? 'Documento Word listo' }}</div>
                                        <div style="font-size:0.74rem;color:var(--sp-ink-muted);margin-top:2px;">
                                            {{ \App\Services\StudyPlanDocumentExporter::KIND_LABELS[$docKind] ?? 'Documento Word' }}
                                            @if (! empty($doc['table_rows'])) · {{ count($doc['table_rows']) }} fases @endif
                                            @if (! empty($doc['sections'])) · {{ count($doc['sections']) }} secciones @endif
                                        </div>
                                    </div>
                                    <div style="display:flex;flex-wrap:wrap;gap:8px;">
                                        <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $docMsg->id]) }}" target="_blank" class="sp-btn-primary">
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:15px;height:15px;">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                                            </svg>
                                            Descargar Word (.docx)
                                        </a>
                                        @if ($hasAnswers)
                                            <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $docMsg->id, 'answers' => 1]) }}" target="_blank" class="sp-btn-outline">
                                                Word con clave
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        @endif

                        @if ($planJson)
                            <div class="sp-card">
                                <div style="display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:8px;">
                                    <div style="font-weight:700;font-size:0.92rem;color:var(--sp-ink);">{{ $planJson['title'] ?? $plan->title }}</div>
                                    @if (! empty($planJson['estimated_duration']))
                                        <span class="sp-badge">{{ $planJson['estimated_duration'] }}</span>
                                    @endif
                                </div>
                                @if (! empty($planJson['subject_area']))
                                    <div style="font-size:0.76rem;color:var(--sp-ink-muted);margin-top:2px;">{{ $planJson['subject_area'] }}</div>
                                @endif
                                @if (! empty($planJson['learning_objectives']))
                                    <div style="margin-top:10px;">
                                        <span class="sp-micro-label">Objetivo de aprendizaje</span>
                                        <div>{{ is_array($planJson['learning_objectives']) ? implode(' ', $planJson['learning_objectives']) : $planJson['learning_objectives'] }}</div>
                                    </div>
                                @endif
                            </div>

                            <div class="sp-erca-grid">
                                @foreach ($planJson['phases'] ?? [] as $idx => $phase)
                                    @php
                                        $devText = $phase['development'] ?? (is_array($phase['activities'] ?? null) ? implode(' ', $phase['activities']) : '');
                                        $resText = ! empty($phase['resources'])
                                            ? (is_array($phase['resources']) ? implode(', ', $phase['resources']) : (string) $phase['resources'])
                                            : '';
                                    @endphp
                                    <div class="sp-erca-cell">
                                        <div class="sp-cell-head">
                                            <span class="sp-cell-title">0{{ $idx + 1 }} · {{ $phase['phase'] ?? 'Fase' }}</span>
                                            <span class="sp-badge">{{ $phase['duration_minutes'] ?? 15 }} min</span>
                                        </div>
                                        @if (! empty($phase['objective']))
                                            <div>
                                                <span class="sp-micro-label">Objetivo</span>
                                                <div>{{ $phase['objective'] }}</div>
                                            </div>
                                        @endif
                                        @if (! empty($phase['teacher_script']))
                                            <div>
                                                <span class="sp-micro-label">Guion docente</span>
                                                <div>{{ $phase['teacher_script'] }}</div>
                                            </div>
                                        @endif
                                        @if (! empty($phase['teacher_explanation']))
                                            <div>
                                                <span class="sp-micro-label">Explicación</span>
                                                <div>{{ $phase['teacher_explanation'] }}</div>
                                            </div>
                                        @endif
                                        @if (! empty($phase['worked_example']))
                                            <div class="sp-example-box">
                                                <span class="sp-micro-label">Ejemplo resuelto</span>
                                                <div>{{ $phase['worked_example'] }}</div>
                                            </div>
                                        @endif
                                        @if ($devText !== '')
                                            <div>
                                                <span class="sp-micro-label">Actividades</span>
                                                <div>{{ $devText }}</div>
                                            </div>
                                        @endif
                                        @if ($resText !== '')
                                            <div>
                                                <span class="sp-micro-label">Recursos</span>
                                                <div style="color:var(--sp-ink-muted);">{{ $resText }}</div>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>

                            @if (! empty($planJson['assessment_strategy']))
                                <div class="sp-card">
                                    <span class="sp-micro-label">Criterio de evaluación</span>
                                    <div>{{ $planJson['assessment_strategy'] }}</div>
                                </div>
                            @endif
                        @else
                            @if ($plan->scope_summary)
                                <div class="sp-summary-box">
                                    <span class="sp-micro-label" style="color:inherit;opacity:0.85;">Resumen del tramo actual</span>
                                    <div style="white-space:pre-line;">{{ $plan->scope_summary }}</div>
                                </div>
                            @endif

                            <div class="sp-erca-grid">
                                @foreach ($ercaBlueprint as $bp)
                                    <div class="sp-erca-cell">
                                        <div class="sp-cell-head">
                                            <span class="sp-cell-title">{{ $bp['num'] }} · {{ $bp['name'] }}</span>
                                            <span class="sp-badge">Pendiente</span>
                                        </div>
                                        <div style="color:var(--sp-ink-muted);font-size:0.78rem;">{{ $bp['desc'] }}</div>
                                    </div>
                                @endforeach
                            </div>

                            @if ($sections !== [])
                                <div>
                                    <span class="sp-micro-label" style="margin-bottom:8px;">Índice del libro ({{ count($sections) }})</span>
                                    <div class="sp-index-grid">
                                        @foreach ($sections as $sec)
                                            <div class="sp-index-item">
                                                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:500;">{{ $sec['title'] }}</span>
                                                <span style="flex-shrink:0;font-size:0.72rem;color:var(--sp-ink-muted);font-variant-numeric:tabular-nums;">págs. {{ $sec['page_start'] }}–{{ $sec['page_end'] }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                        @endif
                    </div>
                </div>

                {{-- PANEL DERECHO: Conversación con bloqueo de turno + Drag & Drop --}}
                <div
                    class="sp-panel"
                    x-data="{
                        draft: @js($chatInput),
                        sending: false,
                        serverBusy: @js($isServerBusy),
                        hasImages: @js($hasAttachedImages),
                        dragging: false,
                        pendingText: '',
                        isLocked() {
                            return this.sending || this.serverBusy;
                        },
                        scrollBottom() {
                            this.$nextTick(() => {
                                if (this.$refs.messagesBox) {
                                    this.$refs.messagesBox.scrollTop = this.$refs.messagesBox.scrollHeight;
                                }
                            });
                        },
                        handleDrop(event) {
                            this.dragging = false;
                            if (this.isLocked()) return;
                            const allowed = ['image/jpeg', 'image/png', 'image/webp'];
                            const files = Array.from(event.dataTransfer?.files || []).filter(f => allowed.includes(f.type)).slice(0, 4);
                            if (files.length && this.$refs.fileInput) {
                                const dt = new DataTransfer();
                                files.forEach(f => dt.items.add(f));
                                this.$refs.fileInput.files = dt.files;
                                this.$refs.fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        },
                        submitTurn() {
                            if (this.isLocked()) return;
                            const text = (this.draft || '').trim();
                            if (!text && !this.hasImages) return;
                            this.sending = true;
                            this.pendingText = text;
                            this.draft = '';
                            this.scrollBottom();
                            this.$wire.sendChatMessage(text)
                                .catch(() => {
                                    this.draft = text;
                                })
                                .finally(() => {
                                    this.sending = false;
                                    this.pendingText = '';
                                    this.scrollBottom();
                                });
                        }
                    }"
                    x-init="scrollBottom(); new MutationObserver(() => scrollBottom()).observe($refs.messagesBox, { childList: true, subtree: true });"
                >
                    <span class="sr-only" x-effect="serverBusy = {{ $isServerBusy ? 'true' : 'false' }}; hasImages = {{ $hasAttachedImages ? 'true' : 'false' }};"></span>
                    <div class="sp-panel-header">
                        <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><strong>Libro:</strong> {{ $plan->material?->title ?? '—' }}</span>
                        <span class="sp-badge" x-text="isLocked() ? 'Respondiendo…' : 'Chat activo'">{{ $isServerBusy ? 'Respondiendo…' : 'Chat activo' }}</span>
                    </div>

                    @if ($isServerBusy)
                        <div wire:poll.3s class="sr-only" role="status">Preparando respuesta…</div>
                    @endif

                    <div
                        class="sp-scroll-area"
                        x-ref="messagesBox"
                        data-msg-count="{{ $plan->messages->count() }}"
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
                                        <div class="sp-inline-doc-links">
                                            <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $msg->id]) }}" target="_blank" class="sp-btn-outline">
                                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:14px;height:14px;">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                                                </svg>
                                                Descargar Word (.docx)
                                            </a>
                                            @if ($bubbleHasAnswers)
                                                <a href="{{ route('library.study-plan.document.docx', ['plan' => $plan->id, 'message' => $msg->id, 'answers' => 1]) }}" target="_blank" class="sp-btn-outline">
                                                    Word con clave docente
                                                </a>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endforeach

                        <template x-if="sending && pendingText !== ''">
                            <div class="sp-bubble-row is-user">
                                <div class="sp-bubble is-user">
                                    <div class="sp-bubble-author">Docente</div>
                                    <div x-text="pendingText"></div>
                                </div>
                            </div>
                        </template>

                        <div
                            x-show="isLocked()"
                            x-cloak
                            class="sp-bubble-row is-assistant"
                            aria-live="polite"
                        >
                            <div class="sp-bubble is-assistant" style="width:72%;max-width:340px;">
                                <div class="sp-bubble-author">Asistente Educa IA</div>
                                <div style="display:flex;flex-direction:column;gap:8px;margin-top:6px;">
                                    <div class="sp-skeleton-bar" style="width:92%;"></div>
                                    <div class="sp-skeleton-bar" style="width:76%;"></div>
                                    <div class="sp-skeleton-bar" style="width:58%;"></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="sp-composer-wrap">
                        @if ($plan->agent_status === 'failed' && $plan->stage === 'preparing')
                            <div role="alert" class="sp-alert-error" style="margin-top:0;">
                                No se pudo preparar el resumen inicial. Crea una nueva sesión para reintentarlo.
                            </div>
                        @else
                            <form
                                x-on:submit.prevent="submitTurn()"
                                x-on:dragover.prevent="if (!isLocked()) dragging = true"
                                x-on:dragleave.prevent="dragging = false"
                                x-on:drop.prevent="handleDrop($event)"
                                class="sp-composer"
                                x-bind:class="{ 'is-dragging': dragging, 'is-locked': isLocked() }"
                            >
                                @if ($hasAttachedImages)
                                    <div class="sp-thumbs-row">
                                        @foreach ($chatImages as $i => $photo)
                                            @if ($photo instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile)
                                                <div class="sp-thumb-chip">
                                                    @if ($photo->isPreviewable() && in_array($photo->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true))
                                                        <img src="{{ $photo->temporaryUrl() }}" alt="">
                                                    @endif
                                                    <button
                                                        type="button"
                                                        class="sp-thumb-remove"
                                                        wire:click="removeChatImage({{ $i }})"
                                                        x-bind:disabled="isLocked()"
                                                        aria-label="Quitar imagen {{ $i + 1 }}"
                                                    >
                                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.4" stroke="currentColor" style="width:11px;height:11px;">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            @endif
                                        @endforeach
                                        <div wire:loading wire:target="chatImages" class="sp-thumb-chip">
                                            <div class="sp-skeleton-bar" style="width:100%;height:100%;border-radius:0;"></div>
                                        </div>
                                    </div>
                                @else
                                    <div wire:loading wire:target="chatImages" class="sp-thumbs-row">
                                        <div class="sp-thumb-chip">
                                            <div class="sp-skeleton-bar" style="width:100%;height:100%;border-radius:0;"></div>
                                        </div>
                                    </div>
                                @endif

                                <div class="sp-composer-row">
                                    <label
                                        class="sp-icon-trigger"
                                        x-bind:class="{ 'is-disabled': isLocked() }"
                                        title="Adjuntar o soltar imágenes"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" style="width:18px;height:18px;">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                                        </svg>
                                        <input
                                            x-ref="fileInput"
                                            type="file"
                                            multiple
                                            accept="image/jpeg,image/png,image/webp"
                                            class="sr-only"
                                            wire:model="chatImages"
                                            @disabled($isServerBusy)
                                            x-bind:disabled="isLocked()"
                                        >
                                    </label>

                                    <input
                                        type="text"
                                        x-model="draft"
                                        @disabled($isServerBusy)
                                        x-bind:disabled="isLocked()"
                                        x-bind:placeholder="isLocked() ? 'Esperando respuesta del asistente…' : @js($plan->stage === 'awaiting_scope' ? 'Indica la unidad o rango de páginas (o suelta una imagen aquí)…' : 'Escribe para ajustar el plan ERCA o confirma para generar el Word…')"
                                        class="sp-chat-input"
                                        autocomplete="off"
                                    />

                                    <button
                                        type="submit"
                                        class="sp-btn-primary"
                                        @disabled($isServerBusy)
                                        x-bind:disabled="isLocked() || (draft.trim() === '' && !hasImages)"
                                        wire:loading.attr="disabled"
                                        wire:target="sendChatMessage,chatImages"
                                    >
                                        <span>Enviar</span>
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width:14px;height:14px;">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 12 3.269 3.125A59.769 59.769 0 0 1 21.485 12 59.768 59.768 0 0 1 3.27 20.875L5.999 12Zm0 0h7.5" />
                                        </svg>
                                    </button>
                                </div>
                            </form>

                            @if ($plan->agent_status === 'failed')
                                <div role="alert" class="sp-alert-error">
                                    No se pudo procesar el mensaje anterior. Vuelve a intentarlo.
                                </div>
                            @endif
                            @error('chatImages')
                                <div role="alert" class="sp-alert-error">{{ $message }}</div>
                            @enderror
                            @error('chatImages.*')
                                <div role="alert" class="sp-alert-error">{{ $message }}</div>
                            @enderror
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </x-filament::modal>
</x-filament-panels::page>
