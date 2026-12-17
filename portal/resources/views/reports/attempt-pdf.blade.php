@php
    use App\Services\ProctoringTracker;

    $tz = 'America/Guayaquil';
    $questions = json_decode($attempt->questions, true) ?? [];
    $expected = preg_split('/\R/u', trim($attempt->expected ?? ''));
    $answersByPos = $answers->keyBy('position');
    $warningCount = $warnings->count();
    $isSuspended = ! empty($attempt->suspended_at);
    $isFinished = ! empty($attempt->finished_at);

    $statusLabel = $isSuspended ? 'Suspendido automáticamente' : ($isFinished ? 'Finalizado' : 'En curso');
    $statusClass = $isSuspended ? 'badge-danger' : ($isFinished ? 'badge-success' : 'badge-neutral');

    $displayScore = $attempt->grade !== null ? $attempt->grade : $attempt->suggested_grade;
    $scoreSource = $attempt->grade !== null ? 'Calificación confirmada por docente' : ($attempt->suggested_grade !== null ? 'Calificación sugerida por IA' : 'Pendiente de calificación');
    $scoreColor = $displayScore === null ? '#64748b' : ($displayScore >= 70 ? '#125346' : ($displayScore >= 50 ? '#b45309' : '#b91c1c'));

    $integrityLabel = $isSuspended ? 'Suspendido por infracciones' : ($warningCount > 0 ? 'Con advertencias' : 'Sin incidentes');
    $integrityClass = $isSuspended ? 'badge-danger' : ($warningCount > 0 ? 'badge-warn' : 'badge-success');
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe de Evaluación · {{ $attempt->title }}</title>
    <style>
        @page {
            margin: 18mm 15mm 20mm 15mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9.5pt;
            line-height: 1.48;
            color: #0f2730;
            background: #ffffff;
        }
        .footer {
            position: fixed;
            bottom: -12mm;
            left: 0;
            right: 0;
            height: 10mm;
            border-top: 1px solid #d5e2e7;
            padding-top: 3mm;
            font-size: 7.5pt;
            color: #607b85;
        }
        .footer-table {
            width: 100%;
            border-collapse: collapse;
        }
        .footer-right {
            text-align: right;
        }
        .page-num::after {
            content: counter(page);
        }

        /* Header Banner */
        .hero {
            background: #08161e;
            color: #f1f9fb;
            border-radius: 10px;
            padding: 16px 20px;
            border-bottom: 4px solid #71f2d5;
            margin-bottom: 14px;
        }
        .hero-table {
            width: 100%;
            border-collapse: collapse;
        }
        .hero-brand {
            font-size: 8pt;
            font-weight: bold;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            color: #71f2d5;
            margin-bottom: 5px;
        }
        .hero-title {
            font-size: 16pt;
            font-weight: bold;
            color: #ffffff;
            margin: 0 0 4px 0;
            line-height: 1.2;
        }
        .hero-sub {
            font-size: 9pt;
            color: #b7d0d7;
            margin: 0;
        }
        .hero-meta {
            text-align: right;
            vertical-align: top;
            font-size: 8pt;
            color: #b7d0d7;
            width: 34%;
        }
        .hero-meta strong {
            display: block;
            color: #ffffff;
            font-size: 9pt;
            margin-bottom: 2px;
        }

        /* Suspension Alert */
        .alert-suspended {
            background: #fef2f2;
            border: 1px solid #fca5a5;
            border-left: 4px solid #dc2626;
            border-radius: 8px;
            padding: 10px 14px;
            margin-bottom: 14px;
            color: #7f1d1d;
        }
        .alert-suspended strong {
            display: block;
            font-size: 10pt;
            color: #991b1b;
            margin-bottom: 2px;
        }

        /* Executive Summary KPI Cards */
        .kpi-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px 0;
            margin: 0 -8px 14px -8px;
        }
        .kpi-card {
            width: 25%;
            vertical-align: top;
            background: #f6fafb;
            border: 1px solid #d5e2e7;
            border-radius: 8px;
            padding: 10px 11px;
        }
        .kpi-label {
            font-size: 7.2pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .6px;
            color: #53717c;
            margin-bottom: 4px;
        }
        .kpi-value {
            font-size: 11.5pt;
            font-weight: bold;
            color: #0b242d;
            line-height: 1.25;
        }
        .kpi-sub {
            font-size: 7.8pt;
            color: #5a757f;
            margin-top: 3px;
        }
        .score-bar-track {
            width: 100%;
            height: 6px;
            background: #dce7ec;
            border-radius: 4px;
            margin-top: 6px;
            overflow: hidden;
        }
        .score-bar-fill {
            height: 6px;
            border-radius: 4px;
        }

        /* Badges */
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 999px;
            font-size: 7.5pt;
            font-weight: bold;
        }
        .badge-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
        }
        .badge-warn {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fcd34d;
        }
        .badge-danger {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
        }
        .badge-neutral {
            background: #e2e8f0;
            color: #334155;
            border: 1px solid #cbd5e1;
        }

        /* Section Blocks */
        .section {
            margin-bottom: 14px;
        }
        .section-title {
            font-size: 10.5pt;
            font-weight: bold;
            color: #0b242d;
            border-bottom: 2px solid #125346;
            padding-bottom: 4px;
            margin: 0 0 8px 0;
        }
        .card {
            background: #ffffff;
            border: 1px solid #d5e2e7;
            border-radius: 8px;
            padding: 10px 12px;
            margin-bottom: 8px;
            page-break-inside: avoid;
        }
        .card-muted {
            background: #f8fbfc;
        }
        .pre-text {
            white-space: pre-wrap;
            margin: 0;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 8.8pt;
            color: #1e3b45;
        }

        /* Questions & Answers */
        .qa-header {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .qa-number {
            font-size: 7.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #125346;
        }
        .qa-question {
            font-size: 10pt;
            font-weight: bold;
            color: #0b242d;
            margin: 2px 0 0 0;
        }
        .qa-status {
            text-align: right;
            vertical-align: top;
            width: 28%;
        }
        .qa-expected {
            background: #edf8f5;
            border: 1px solid #c2e5dc;
            border-radius: 6px;
            padding: 6px 9px;
            margin: 6px 0;
            font-size: 8.5pt;
            color: #104238;
        }
        .qa-transcript {
            background: #f7fafb;
            border: 1px solid #dde8ec;
            border-radius: 6px;
            padding: 7px 10px;
            margin-top: 6px;
        }
        .qa-label {
            display: block;
            font-size: 7.4pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #53717c;
            margin-bottom: 3px;
        }

        /* Supervision Audit Table */
        .audit-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.5pt;
        }
        .audit-table th {
            background: #0e2630;
            color: #f1f9fb;
            text-align: left;
            padding: 6px 9px;
            font-size: 7.8pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .4px;
        }
        .audit-table td {
            padding: 6px 9px;
            border-bottom: 1px solid #e1ecef;
            color: #17343e;
        }
        .audit-table tr:nth-child(even) td {
            background: #f8fbfc;
        }
        .clean-box {
            background: #edf8f5;
            border: 1px solid #b5e0d4;
            border-radius: 8px;
            padding: 9px 12px;
            color: #0f4c3f;
            font-size: 8.8pt;
        }
    </style>
</head>
<body>
    <div class="footer">
        <table class="footer-table">
            <tr>
                <td>Educa IA · Informe oficial de evaluación oral · {{ $attempt->institution_name }}</td>
                <td class="footer-right">Intento #{{ $attempt->id }} · Emitido {{ $generatedAt->format('d/m/Y H:i') }} (Ecuador) · Pág. <span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    <div class="hero">
        <table class="hero-table">
            <tr>
                <td>
                    <div class="hero-brand">Educa IA · Informe de Evaluación Oral</div>
                    <div class="hero-title">{{ $attempt->title }}</div>
                    <p class="hero-sub">{{ $attempt->institution_name }}</p>
                </td>
                <td class="hero-meta">
                    <strong>Intento #{{ $attempt->id }}</strong>
                    Emitido: {{ $generatedAt->format('d/m/Y H:i') }}<br>
                    Hora de Ecuador continental
                </td>
            </tr>
        </table>
    </div>

    @if($isSuspended)
        <div class="alert-suspended">
            <strong>Evaluación suspendida automáticamente</strong>
            Registrada el {{ now()->setTimestamp($attempt->suspended_at)->timezone($tz)->format('d/m/Y H:i:s') }} (Ecuador) ·
            Motivo: {{ ProctoringTracker::LABELS[$attempt->suspension_reason] ?? 'Infracciones reiteradas de supervisión' }}.
        </div>
    @endif

    <table class="kpi-grid">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Participante</div>
                <div class="kpi-value">{{ $attempt->name }}</div>
                <div class="kpi-sub">
                    @if(! empty($attempt->participant_id))
                        Cédula: {{ $attempt->participant_id }}
                    @elseif(! empty($attempt->student_email))
                        {{ $attempt->student_email }}
                    @else
                        Participante registrado
                    @endif
                </div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Estado</div>
                <div style="margin-top:3px"><span class="badge {{ $statusClass }}">{{ $statusLabel }}</span></div>
                <div class="kpi-sub">
                    @if($isFinished)
                        Cierre: {{ now()->setTimestamp($attempt->finished_at)->timezone($tz)->format('d/m/Y H:i') }}
                    @else
                        En evaluación
                    @endif
                </div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Calificación</div>
                <div class="kpi-value" style="color: {{ $scoreColor }}">
                    {{ $displayScore !== null ? $displayScore.' / 100' : 'Pendiente' }}
                </div>
                <div class="kpi-sub">{{ $scoreSource }}</div>
                @if($displayScore !== null)
                    <div class="score-bar-track">
                        <div class="score-bar-fill" style="width: {{ max(0, min(100, (int) $displayScore)) }}%; background: {{ $scoreColor }};"></div>
                    </div>
                @endif
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Supervisión</div>
                <div class="kpi-value">{{ $warningCount }} / {{ $maxStrikes }} avisos</div>
                <div style="margin-top:4px"><span class="badge {{ $integrityClass }}">{{ $integrityLabel }}</span></div>
            </td>
        </tr>
    </table>

    @if($attempt->suggestion || $attempt->feedback)
        <div class="section">
            <h2 class="section-title">Evaluación y observaciones</h2>
            @if($attempt->suggestion)
                <div class="card card-muted">
                    <span class="qa-label">Análisis y nota sugerida ({{ $attempt->suggested_grade ?? '—' }}/100)</span>
                    <p class="pre-text">{{ $attempt->suggestion }}</p>
                </div>
            @endif
            @if($attempt->feedback)
                <div class="card">
                    <span class="qa-label">Observaciones del docente</span>
                    <p class="pre-text">{{ $attempt->feedback }}</p>
                </div>
            @endif
        </div>
    @endif

    <div class="section">
        <h2 class="section-title">Rúbrica de evaluación</h2>
        <div class="card card-muted">
            <p class="pre-text">{{ $attempt->rubric }}</p>
        </div>
    </div>

    <div class="section">
        <h2 class="section-title">Respuestas por pregunta ({{ count($questions) }})</h2>
        @foreach($questions as $index => $questionText)
            @php
                $answer = $answersByPos->get($index);
                $expectedLine = $expected[$index] ?? null;
                $turnBadge = match($answer?->closed_by) {
                    'confirmed' => ['Confirmada', 'badge-success'],
                    'timeout' => ['Tiempo agotado', 'badge-warn'],
                    'suspended' => ['Interrumpida por suspensión', 'badge-danger'],
                    default => $answer ? ['Turno registrado', 'badge-neutral'] : ['Sin responder', 'badge-neutral'],
                };
            @endphp
            <div class="card">
                <table class="qa-header">
                    <tr>
                        <td>
                            <div class="qa-number">Pregunta {{ $index + 1 }}</div>
                            <div class="qa-question">{{ $questionText }}</div>
                        </td>
                        <td class="qa-status">
                            <span class="badge {{ $turnBadge[1] }}">{{ $turnBadge[0] }}</span>
                        </td>
                    </tr>
                </table>

                @if(filled($expectedLine) && $expectedLine !== '-')
                    <div class="qa-expected">
                        <strong>Respuesta esperada:</strong> {{ $expectedLine }}
                    </div>
                @endif

                <div class="qa-transcript">
                    <span class="qa-label">Respuesta oral transcrita</span>
                    <p class="pre-text">@if(! $answer)No respondida.@elseif($answer->transcript === '')Sin respuesta transcrita.@else{{ $answer->transcript ?? 'Transcripción pendiente.' }}@endif</p>
                </div>
            </div>
        @endforeach
    </div>

    <div class="section">
        <h2 class="section-title">Registro de supervisión y cámara ({{ $warningCount }})</h2>
        @if($warningCount === 0)
            <div class="clean-box">
                No se registraron incidentes de cámara, objetos prohibidos ni cambios de pestaña durante esta evaluación.
            </div>
        @else
            <table class="audit-table">
                <thead>
                    <tr>
                        <th style="width: 14%">Aviso</th>
                        <th style="width: 24%">Fecha y hora (Ecuador)</th>
                        <th style="width: 42%">Incidente detectado</th>
                        <th style="width: 20%">Acción</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($warnings as $idx => $warning)
                        @php
                            $strikeNo = $warning->strike ?? ($idx + 1);
                            $triggeredSuspension = $isSuspended && $strikeNo >= $maxStrikes;
                        @endphp
                        <tr>
                            <td><strong>Aviso {{ $strikeNo }}/{{ $maxStrikes }}</strong></td>
                            <td>{{ now()->setTimestamp($warning->observed_at)->timezone($tz)->format('d/m/Y H:i:s') }}</td>
                            <td>{{ ProctoringTracker::LABELS[$warning->kind] ?? $warning->kind }}</td>
                            <td>
                                @if($triggeredSuspension)
                                    <span class="badge badge-danger">Suspensión</span>
                                @else
                                    <span class="badge badge-warn">Advertencia</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</body>
</html>
