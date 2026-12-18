@php
    use App\Services\ProctoringTracker;
    use Carbon\Carbon;
    use Illuminate\Support\Str;

    $tz = 'America/Guayaquil';
    $totalAttempts = $attempts->count();
    $suspendedCount = $attempts->filter(fn ($a) => ! empty($a->suspended_at))->count();
    $finishedCount = $attempts->filter(fn ($a) => ! empty($a->finished_at) && empty($a->suspended_at))->count();
    $pendingCount = $totalAttempts - $suspendedCount - $finishedCount;

    $uniqueParticipants = $attempts->map(fn ($a) => $a->participant_id ?: ($a->student_email ?: $a->name))->filter()->unique()->count();

    $scores = $attempts->map(fn ($a) => $a->grade ?? $a->suggested_grade)->filter(fn ($v) => $v !== null);
    $avgScore = $scores->count() ? round($scores->avg(), 1) : null;

    $totalWarnings = $warningsByAttempt->flatten()->count();

    $monthsEs = [
        '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
        '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
        '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre',
    ];
    $monthLabel = 'Todos los meses';
    if (! empty($filters['month'])) {
        [$yr, $mo] = explode('-', $filters['month']);
        $monthLabel = ($monthsEs[$mo] ?? $mo).' '.$yr;
    }

    $statusLabels = [
        'all' => 'Todos',
        'finished' => 'Finalizados',
        'suspended' => 'Suspendidos',
        'pending' => 'Pendientes',
    ];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Reporte Consolidado · {{ $institution->name }}</title>
    <style>
        @page {
            margin: 15mm 13mm 18mm 13mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 8.8pt;
            line-height: 1.42;
            color: #0f2730;
            background: #ffffff;
        }
        .footer {
            position: fixed;
            bottom: -11mm;
            left: 0;
            right: 0;
            height: 9mm;
            border-top: 1px solid #d5e2e7;
            padding-top: 2.5mm;
            font-size: 7.4pt;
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

        .hero {
            background: #08161e;
            color: #f1f9fb;
            border-radius: 10px;
            padding: 14px 18px;
            border-bottom: 4px solid #71f2d5;
            margin-bottom: 12px;
        }
        .hero-table {
            width: 100%;
            border-collapse: collapse;
        }
        .hero-brand {
            font-size: 7.8pt;
            font-weight: bold;
            letter-spacing: 1.1px;
            text-transform: uppercase;
            color: #71f2d5;
            margin-bottom: 4px;
        }
        .hero-title {
            font-size: 15pt;
            font-weight: bold;
            color: #ffffff;
            margin: 0 0 3px 0;
        }
        .hero-sub {
            font-size: 8.8pt;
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
            font-size: 8.8pt;
            margin-bottom: 2px;
        }

        .filters-bar {
            background: #f3f8f9;
            border: 1px solid #d2e2e7;
            border-radius: 8px;
            padding: 8px 12px;
            margin-bottom: 12px;
            font-size: 8.2pt;
            color: #1c3c47;
        }
        .filters-bar strong {
            color: #0b242d;
        }
        .filter-sep {
            color: #8aa5ae;
            padding: 0 7px;
        }

        .kpi-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px 0;
            margin: 0 -8px 12px -8px;
        }
        .kpi-card {
            width: 25%;
            vertical-align: top;
            background: #f8fbfc;
            border: 1px solid #d5e2e7;
            border-radius: 8px;
            padding: 9px 11px;
        }
        .kpi-label {
            font-size: 7pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #53717c;
            margin-bottom: 3px;
        }
        .kpi-value {
            font-size: 13pt;
            font-weight: bold;
            color: #0b242d;
            line-height: 1.2;
        }
        .kpi-sub {
            font-size: 7.6pt;
            color: #5a757f;
            margin-top: 3px;
        }

        .section-title {
            font-size: 10pt;
            font-weight: bold;
            color: #0b242d;
            border-bottom: 2px solid #125346;
            padding-bottom: 3px;
            margin: 0 0 8px 0;
        }

        .report-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.2pt;
        }
        .report-table th {
            background: #0e2630;
            color: #f1f9fb;
            text-align: left;
            padding: 6px 8px;
            font-size: 7.4pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: .4px;
        }
        .report-table td {
            padding: 6px 8px;
            border-bottom: 1px solid #e1ecef;
            vertical-align: top;
            color: #17343e;
        }
        .report-table tr:nth-child(even) td {
            background: #f8fbfc;
        }
        .muted {
            color: #5e7a84;
            font-size: 7.5pt;
        }

        .badge {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 999px;
            font-size: 7.2pt;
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
        .empty-box {
            background: #f8fbfc;
            border: 1px dashed #b9ced6;
            border-radius: 8px;
            padding: 18px;
            text-align: center;
            color: #4f6c76;
            font-size: 9pt;
        }
        .scenario-box {
            background: #edf8f5;
            border: 1px solid #bfe4da;
            border-radius: 8px;
            padding: 8px 12px;
            margin-bottom: 10px;
            font-size: 8.2pt;
            color: #0f4539;
        }
    </style>
</head>
<body>
    <div class="footer">
        <table class="footer-table">
            <tr>
                <td>Educa IA · Reporte Consolidado de Evaluaciones · {{ $institution->name }}</td>
                <td class="footer-right">Emitido {{ $generatedAt->format('d/m/Y H:i') }} (Ecuador) · Pág. <span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    <div class="hero">
        <table class="hero-table">
            <tr>
                <td>
                    <div class="hero-brand">Educa IA · Reporte Consolidado</div>
                    <div class="hero-title">{{ $selectedExam ? $selectedExam->title : 'Evaluaciones orales y supervisión' }}</div>
                    <p class="hero-sub">{{ $institution->name }}</p>
                </td>
                <td class="hero-meta">
                    <strong>{{ $monthLabel }}</strong>
                    Emitido: {{ $generatedAt->format('d/m/Y H:i') }}<br>
                    Hora de Ecuador continental
                </td>
            </tr>
        </table>
    </div>

    <div class="filters-bar">
        <strong>Filtros aplicados:</strong>
        <span class="filter-sep">|</span>
        Grupo: <strong>{{ !empty($selectedGroup) ? $selectedGroup->name : 'Todos' }}</strong>
        <span class="filter-sep">|</span>
        Mes: <strong>{{ $monthLabel }}</strong>
        <span class="filter-sep">|</span>
        Cédula: <strong>{{ $filters['cedula'] !== '' ? $filters['cedula'] : 'Todas' }}</strong>
        <span class="filter-sep">|</span>
        Evaluación / Escenario: <strong>{{ $selectedExam ? $selectedExam->title : 'Todas' }}</strong>
        <span class="filter-sep">|</span>
        Estado: <strong>{{ $statusLabels[$filters['status']] ?? 'Todos' }}</strong>
    </div>

    @if($selectedExam && filled($selectedExam->scenario))
        <div class="scenario-box">
            <strong>Escenario evaluado:</strong> {{ Str::limit(trim($selectedExam->scenario), 320) }}
        </div>
    @endif

    <table class="kpi-grid">
        <tr>
            <td class="kpi-card">
                <div class="kpi-label">Total intentos</div>
                <div class="kpi-value">{{ $totalAttempts }}</div>
                <div class="kpi-sub">{{ $finishedCount }} finalizados · {{ $suspendedCount }} suspendidos · {{ $pendingCount }} pendientes</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Participantes únicos</div>
                <div class="kpi-value">{{ $uniqueParticipants }}</div>
                <div class="kpi-sub">Identificados por cédula o cuenta</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Promedio de nota</div>
                <div class="kpi-value" style="color: #125346">{{ $avgScore !== null ? $avgScore.' / 100' : 'Sin notas' }}</div>
                <div class="kpi-sub">{{ $scores->count() }} {{ $scores->count() === 1 ? 'intento calificado' : 'intentos calificados' }}</div>
            </td>
            <td class="kpi-card">
                <div class="kpi-label">Incidentes de supervisión</div>
                <div class="kpi-value" style="color: {{ $suspendedCount > 0 ? '#b91c1c' : '#0b242d' }}">{{ $totalWarnings }}</div>
                <div class="kpi-sub">{{ $suspendedCount }} {{ $suspendedCount === 1 ? 'evaluación suspendida' : 'evaluaciones suspendidas' }}</div>
            </td>
        </tr>
    </table>

    <h2 class="section-title">Detalle de intentos ({{ $totalAttempts }})</h2>

    @if($totalAttempts === 0)
        <div class="empty-box">
            No se encontraron intentos con los filtros seleccionados.
        </div>
    @else
        <table class="report-table">
            <thead>
                <tr>
                    <th style="width: 11%">Fecha (EC)</th>
                    <th style="width: 12%">Cédula</th>
                    <th style="width: 19%">Participante</th>
                    <th style="width: 22%">Evaluación / Escenario</th>
                    <th style="width: 11%">Estado</th>
                    <th style="width: 10%">Calificación</th>
                    <th style="width: 15%">Supervisión</th>
                </tr>
            </thead>
            <tbody>
                @foreach($attempts as $attempt)
                    @php
                        $warnings = $warningsByAttempt->get($attempt->id, collect());
                        $wCount = $warnings->count();
                        $isSuspended = ! empty($attempt->suspended_at);
                        $isFinished = ! empty($attempt->finished_at);
                        $badge = $isSuspended ? ['Suspendido', 'badge-danger'] : ($isFinished ? ['Finalizado', 'badge-success'] : ['Pendiente', 'badge-neutral']);
                        $scoreText = $attempt->grade !== null
                            ? $attempt->grade.'/100'
                            : ($attempt->suggested_grade !== null ? $attempt->suggested_grade.'/100 (IA)' : 'Pendiente');
                        $warningSummary = $warnings->map(fn ($w) => ProctoringTracker::LABELS[$w->kind] ?? $w->kind)->unique()->implode(', ');
                    @endphp
                    <tr>
                        <td>
                            <strong>{{ now()->setTimestamp((int) $attempt->effective_at)->timezone($tz)->format('d/m/Y') }}</strong><br>
                            <span class="muted">{{ now()->setTimestamp((int) $attempt->effective_at)->timezone($tz)->format('H:i') }}</span>
                        </td>
                        <td><strong>{{ $attempt->participant_id ?: '—' }}</strong></td>
                        <td>
                            <strong>{{ $attempt->name }}</strong>
                            @if($attempt->student_email)
                                <br><span class="muted">{{ $attempt->student_email }}</span>
                            @endif
                        </td>
                        <td>
                            <strong>{{ $attempt->title }}</strong>@if(!empty($attempt->group_name)) · <span class="badge badge-neutral">{{ $attempt->group_name }}</span>@endif<br>
                            <span class="muted">{{ Str::limit(trim($attempt->scenario ?? ''), 75) }}</span>
                        </td>
                        <td><span class="badge {{ $badge[1] }}">{{ $badge[0] }}</span></td>
                        <td>
                            <strong>{{ $scoreText }}</strong>
                            @if(filled($attempt->feedback))
                                <br><span class="muted">{{ Str::limit(trim($attempt->feedback), 45) }}</span>
                            @endif
                        </td>
                        <td>
                            @if($wCount === 0)
                                <span class="badge badge-success">0/{{ $maxStrikes }}</span>
                            @else
                                <span class="badge {{ $isSuspended ? 'badge-danger' : 'badge-warn' }}">{{ $wCount }}/{{ $maxStrikes }} avisos</span><br>
                                <span class="muted">{{ Str::limit($warningSummary, 60) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
