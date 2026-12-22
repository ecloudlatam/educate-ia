<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $document['title'] ?? $kindLabel }}</title>
    <style>
        @page { margin: 22mm 18mm 20mm 18mm; }
        body { font-family: "DejaVu Sans", sans-serif; color: #0f172a; font-size: 10.5pt; line-height: 1.5; margin: 0; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 10px; margin-bottom: 14px; }
        .eyebrow { font-size: 8.5pt; font-weight: bold; color: #0f766e; text-transform: uppercase; letter-spacing: 0.04em; }
        h1 { font-size: 16pt; margin: 4px 0 4px 0; color: #0f172a; }
        .subtitle { font-size: 10pt; color: #475569; margin: 0 0 6px 0; }
        .meta { font-size: 8.8pt; color: #334155; }
        .badge-key { display: inline-block; background: #fef3c7; color: #92400e; border: 1px solid #f59e0b; padding: 2px 7px; border-radius: 4px; font-weight: bold; font-size: 8pt; margin-left: 6px; }
        .student-box { border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 12px; margin-bottom: 14px; background: #f8fafc; }
        .student-table { width: 100%; border-collapse: collapse; font-size: 9.5pt; }
        .student-table td { padding: 4px 6px; }
        .instructions { background: #f0fdfa; border-left: 3px solid #0f766e; padding: 8px 12px; margin-bottom: 16px; font-size: 9.8pt; }
        .section { margin-bottom: 18px; page-break-inside: avoid; }
        .section h2 { font-size: 12pt; color: #0f766e; margin: 0 0 4px 0; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; }
        .section-instr { font-size: 9.5pt; font-weight: bold; color: #334155; margin: 4px 0 6px 0; }
        .section-body { margin: 4px 0 8px 0; }
        .figures { margin: 8px 0 10px 0; text-align: center; }
        .figures img { max-width: 85%; max-height: 220px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 3px; background: #fff; }
        .fig-caption { font-size: 8.5pt; color: #64748b; margin-top: 3px; }
        .item { margin: 8px 0; }
        .answer-line { border-bottom: 1px dotted #94a3b8; height: 18px; margin: 4px 0 10px 0; }
        .answer-key { background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 5px; padding: 8px 10px; margin-top: 8px; font-size: 9.2pt; color: #065f46; }
        .teacher-notes { background: #fffbeb; border: 1px solid #fde68a; border-radius: 5px; padding: 9px 12px; margin-top: 14px; font-size: 9.2pt; color: #78350f; }
    </style>
</head>
<body>
    @php
        $kind = (string) ($document['document_kind'] ?? 'exam');
        $isStudentSheet = ! $includeAnswers && in_array($kind, ['exam', 'worksheet'], true);
    @endphp
    <div class="header">
        <div class="eyebrow">{{ $institution }} · {{ $kindLabel }}</div>
        <h1>{{ $document['title'] ?? $kindLabel }}</h1>
        @if (! empty($document['subtitle']))
            <p class="subtitle">{{ $document['subtitle'] }}</p>
        @endif
        <div class="meta">
            {{ $document['subject_area'] ?? '' }}
            @if (! empty($document['estimated_duration'])) · Tiempo estimado: {{ $document['estimated_duration'] }} @endif
            · Fecha: {{ $generatedAt->format('d/m/Y') }}
            @if ($includeAnswers)
                <span class="badge-key">CLAVE DOCENTE</span>
            @endif
        </div>
    </div>

    @if ($isStudentSheet)
        <div class="student-box">
            <table class="student-table">
                <tr>
                    <td style="width:65%;"><strong>Estudiante:</strong> ________________________________________</td>
                    <td style="width:35%;"><strong>Fecha:</strong> __________________</td>
                </tr>
                <tr>
                    <td><strong>Curso / Paralelo:</strong> _________________________</td>
                    <td><strong>Calificación:</strong> _______ / 10</td>
                </tr>
            </table>
        </div>
    @endif

    @if (! empty($document['general_instructions']))
        <div class="instructions">
            <strong>Indicaciones generales:</strong> {{ $document['general_instructions'] }}
        </div>
    @endif

    @foreach ($sections as $sec)
        <div class="section">
            @if (! empty($sec['heading']))
                <h2>{{ $sec['heading'] }}</h2>
            @endif
            @if (! empty($sec['instructions']))
                <div class="section-instr">{{ $sec['instructions'] }}</div>
            @endif
            @if (! empty($sec['body']))
                <div class="section-body">{{ $sec['body'] }}</div>
            @endif
            @foreach ($sec['images'] ?? [] as $img)
                <div class="figures">
                    <img src="{{ $img['data_uri'] }}" alt="{{ $img['caption'] }}">
                    @if (! empty($img['caption']))
                        <div class="fig-caption">{{ $img['caption'] }}</div>
                    @endif
                </div>
            @endforeach
            @foreach ($sec['items'] ?? [] as $item)
                <div class="item">
                    <div>{{ $item }}</div>
                    @if ($isStudentSheet)
                        <div class="answer-line"></div>
                    @endif
                </div>
            @endforeach
            @if ($includeAnswers && ! empty($sec['answer_key']))
                <div class="answer-key">
                    <strong>Clave de respuestas:</strong>
                    @foreach ($sec['answer_key'] as $ans)
                        <div>{{ $ans }}</div>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach

    @if ($includeAnswers && ! empty($document['teacher_notes']))
        <div class="teacher-notes">
            <strong>Notas para el docente:</strong> {{ $document['teacher_notes'] }}
        </div>
    @endif
</body>
</html>
