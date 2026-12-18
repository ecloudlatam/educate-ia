@php
    $total = count($items);
    $docLabel = $includeAnswers ? 'Guía del Docente · Clave de Respuestas' : 'Evaluación Escrita · Hoja del Estudiante';
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $material->title }} · {{ $includeAnswers ? 'Clave docente' : 'Evaluación' }}</title>
    <style>
        @page {
            margin: 16mm 14mm 18mm 14mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9.2pt;
            line-height: 1.48;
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

        /* Header */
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
        .hero-kicker {
            font-size: 7.6pt;
            font-weight: bold;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #71f2d5;
            margin-bottom: 4px;
        }
        .hero-title {
            font-size: 15.5pt;
            font-weight: bold;
            color: #ffffff;
            margin: 0 0 3px 0;
            line-height: 1.2;
        }
        .hero-sub {
            font-size: 8.6pt;
            color: #b7d0d7;
            margin: 0;
        }
        .hero-meta {
            text-align: right;
            vertical-align: top;
            width: 34%;
            font-size: 8pt;
            color: #b7d0d7;
        }
        .hero-pill {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 7.4pt;
            font-weight: bold;
            background: {{ $includeAnswers ? '#125346' : '#1b3844' }};
            color: #d8fff5;
            border: 1px solid #71f2d5;
            margin-bottom: 5px;
        }

        /* Student Info Grid */
        .student-box {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 11px;
            border: 1px solid #bfd1d8;
            border-radius: 8px;
        }
        .student-box td {
            padding: 7px 10px;
            border: 1px solid #d5e2e7;
            font-size: 8.4pt;
            color: #203d47;
            background: #f8fbfc;
        }
        .student-label {
            font-weight: bold;
            color: #0b242d;
            margin-right: 4px;
        }
        .student-line {
            color: #93aab3;
        }

        /* Instructions */
        .instructions {
            background: #edf8f5;
            border: 1px solid #bce3d8;
            border-left: 4px solid #125346;
            border-radius: 6px;
            padding: 7px 11px;
            margin-bottom: 12px;
            font-size: 8.3pt;
            color: #0f4338;
        }

        /* Question Cards */
        .q-card {
            border: 1px solid #d2e1e7;
            border-radius: 8px;
            padding: 11px 13px;
            margin-bottom: 10px;
            background: #ffffff;
            page-break-inside: avoid;
        }
        .q-head {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        .q-num {
            display: inline-block;
            background: #125346;
            color: #ffffff;
            font-weight: bold;
            font-size: 8pt;
            padding: 2px 7px;
            border-radius: 5px;
            margin-right: 6px;
        }
        .q-type {
            display: inline-block;
            background: #eef5f7;
            color: #2c515d;
            border: 1px solid #cfe0e6;
            font-size: 7.3pt;
            font-weight: bold;
            padding: 2px 7px;
            border-radius: 999px;
        }
        .q-ref {
            text-align: right;
            font-size: 7.5pt;
            color: #66808a;
        }
        .q-stem {
            font-size: 9.6pt;
            font-weight: bold;
            color: #0b242d;
            margin: 4px 0 8px 0;
            line-height: 1.42;
        }

        /* Matching 2-column table */
        .match-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 8px;
            font-size: 8.6pt;
        }
        .match-table th {
            background: #f1f7f9;
            color: #163742;
            text-align: left;
            padding: 5px 8px;
            border: 1px solid #d2e1e7;
            font-size: 7.8pt;
            text-transform: uppercase;
            letter-spacing: .4px;
        }
        .match-table td {
            padding: 6px 8px;
            border: 1px solid #dde8ec;
            vertical-align: top;
            width: 50%;
        }
        .match-answer-strip {
            background: #f8fbfc;
            border: 1px dashed #b5cad3;
            border-radius: 6px;
            padding: 6px 10px;
            font-size: 8.4pt;
            color: #203e48;
        }
        .match-slot {
            display: inline-block;
            margin-right: 16px;
            font-weight: bold;
        }

        /* Multiple Choice */
        .opt-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 2px;
        }
        .opt-table td {
            padding: 4px 2px;
            vertical-align: top;
            font-size: 8.9pt;
            color: #16343e;
        }
        .opt-box {
            width: 24px;
            font-weight: bold;
            color: #125346;
        }
        .checkbox-sq {
            display: inline-block;
            width: 11px;
            height: 11px;
            border: 1.4px solid #3c5d68;
            border-radius: 2px;
            vertical-align: middle;
        }

        /* True / False */
        .tf-row {
            margin: 6px 0 8px 0;
            font-size: 9pt;
            font-weight: bold;
            color: #13323c;
        }
        .tf-item {
            display: inline-block;
            margin-right: 26px;
        }

        /* Sequence */
        .seq-row {
            padding: 4px 8px;
            margin-bottom: 4px;
            background: #f8fbfc;
            border: 1px solid #dde8ec;
            border-radius: 5px;
            font-size: 8.7pt;
        }

        /* Ruled Lines for Open Questions */
        .answer-lines {
            margin-top: 6px;
        }
        .answer-line {
            border-bottom: 1px solid #b8cbd3;
            height: 20px;
            width: 100%;
        }

        /* Visual Image Options */
        .img-grid {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px 8px;
            margin: 4px -8px 0 -8px;
        }
        .img-cell {
            width: 50%;
            border: 1px solid #cfe0e6;
            border-radius: 7px;
            padding: 7px;
            text-align: center;
            vertical-align: top;
            background: #fafcfd;
        }
        .img-cell-correct {
            border: 2px solid #125346;
            background: #edf8f5;
        }
        .img-cell img {
            max-width: 100%;
            max-height: 120px;
            margin-bottom: 5px;
        }
        .img-caption {
            font-size: 8.2pt;
            font-weight: bold;
            color: #163640;
        }

        /* Teacher Answer Key Callout */
        .answer-key {
            margin-top: 8px;
            padding: 7px 10px;
            background: #edf8f5;
            border: 1px solid #a9ddd0;
            border-left: 3.5px solid #125346;
            border-radius: 6px;
            font-size: 8.5pt;
            color: #0e3f35;
        }
        .answer-key strong {
            color: #093028;
        }

        /* Summary Key Table at End for Teacher */
        .summary-section {
            margin-top: 16px;
            page-break-before: auto;
        }
        .summary-title {
            font-size: 10.5pt;
            font-weight: bold;
            color: #0b242d;
            border-bottom: 2px solid #125346;
            padding-bottom: 4px;
            margin: 0 0 8px 0;
        }
        .summary-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8.3pt;
        }
        .summary-table th {
            background: #0e2630;
            color: #ffffff;
            text-align: left;
            padding: 5px 8px;
            font-size: 7.6pt;
            text-transform: uppercase;
        }
        .summary-table td {
            padding: 5px 8px;
            border-bottom: 1px solid #dde8ec;
            vertical-align: top;
        }
        .summary-table tr:nth-child(even) td {
            background: #f8fbfc;
        }
    </style>
</head>
<body>
    <div class="footer">
        <table class="footer-table">
            <tr>
                <td>{{ $material->institution_name }} · {{ $material->title }}</td>
                <td class="footer-right">{{ $includeAnswers ? 'Guía docente' : 'Evaluación' }} · {{ $generatedAt->format('d/m/Y') }} · Pág. <span class="page-num"></span></td>
            </tr>
        </table>
    </div>

    <div class="hero">
        <table class="hero-table">
            <tr>
                <td>
                    <div class="hero-kicker">{{ $material->institution_name }}@if(!empty($material->group_name)) · {{ $material->group_name }}@endif</div>
                    <div class="hero-title">{{ $material->title }}</div>
                    <p class="hero-sub">Docente: {{ $material->author_name }} · {{ $total }} {{ $total === 1 ? 'pregunta' : 'preguntas' }}</p>
                </td>
                <td class="hero-meta">
                    <span class="hero-pill">{{ $docLabel }}</span><br>
                    Fecha de emisión: {{ $generatedAt->format('d/m/Y') }}
                </td>
            </tr>
        </table>
    </div>

    @if(! $includeAnswers)
        <table class="student-box">
            <tr>
                <td style="width: 58%"><span class="student-label">Nombres y apellidos:</span><span class="student-line">_____________________________________</span></td>
                <td style="width: 42%"><span class="student-label">Cédula:</span><span class="student-line">__________________________</span></td>
            </tr>
            <tr>
                <td><span class="student-label">Curso / Grupo:</span><span class="student-line">__________________________________</span></td>
                <td><span class="student-label">Fecha:</span> ___/___/_____ &nbsp;&nbsp; <span class="student-label">Nota:</span> _____ / _____</td>
            </tr>
        </table>

        <div class="instructions">
            <strong>Indicaciones:</strong> Lee cuidadosamente cada pregunta antes de responder. En las preguntas de selección marca con una <strong>X</strong> una sola alternativa; en relacionar columnas escribe la letra correspondiente en cada casilla; en las preguntas abiertas responde con letra clara.
        </div>
    @else
        <div class="instructions">
            <strong>Documento de uso docente:</strong> Incluye el formato completo del examen junto con la clave de respuestas esperadas y las referencias de página para calificación.
        </div>
    @endif

    @forelse($items as $item)
        <div class="q-card">
            <table class="q-head">
                <tr>
                    <td>
                        <span class="q-num">Pregunta {{ $item['number'] }}</span>
                        <span class="q-type">{{ $item['type_label'] }}</span>
                    </td>
                    <td class="q-ref">
                        @if($includeAnswers && ! empty($item['page_ref']))
                            Ref. pág. {{ $item['page_ref'] }}
                        @endif
                    </td>
                </tr>
            </table>

            <div class="q-stem">{{ $item['stem'] }}</div>

            @if($item['type'] === 'matching' && $item['matching_left'] !== [] && $item['matching_right'] !== [])
                @php($rows = max(count($item['matching_left']), count($item['matching_right'])))
                <table class="match-table">
                    <thead>
                        <tr>
                            <th>Columna A (Concepto / Sección)</th>
                            <th>Columna B (Definición / Característica)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @for($r = 0; $r < $rows; $r++)
                            <tr>
                                <td>
                                    @if(isset($item['matching_left'][$r]))
                                        <strong>{{ $item['matching_left'][$r]['key'] }}.</strong> {{ $item['matching_left'][$r]['text'] }}
                                    @endif
                                </td>
                                <td>
                                    @if(isset($item['matching_right'][$r]))
                                        <strong>{{ $item['matching_right'][$r]['key'] }})</strong> {{ $item['matching_right'][$r]['text'] }}
                                    @endif
                                </td>
                            </tr>
                        @endfor
                    </tbody>
                </table>
                @if(! $includeAnswers)
                    <div class="match-answer-strip">
                        Relación:
                        @foreach($item['matching_left'] as $left)
                            <span class="match-slot">{{ $left['key'] }}. [ &nbsp;&nbsp;&nbsp; ]</span>
                        @endforeach
                    </div>
                @endif
            @elseif($item['type'] === 'multiple_choice' && $item['options'] !== [])
                <table class="opt-table">
                    @foreach($item['options'] as $opt)
                        <tr>
                            <td class="opt-box"><span class="checkbox-sq"></span></td>
                            <td><strong>{{ $opt['key'] }})</strong> {{ $opt['text'] }}</td>
                        </tr>
                    @endforeach
                </table>
            @elseif($item['type'] === 'true_false')
                <div class="tf-row">
                    <span class="tf-item"><span class="checkbox-sq"></span> &nbsp;Verdadero</span>
                    <span class="tf-item"><span class="checkbox-sq"></span> &nbsp;Falso</span>
                </div>
                @if(! $includeAnswers)
                    <div class="answer-lines">
                        <div style="font-size: 7.8pt; color: #54717c;">Justificación breve:</div>
                        <div class="answer-line"></div>
                    </div>
                @endif
            @elseif($item['type'] === 'sequence' && $item['sequence_steps'] !== [])
                @foreach($item['sequence_steps'] as $step)
                    <div class="seq-row"><strong>[{{ $step['key'] }}]</strong> {{ $step['text'] }}</div>
                @endforeach
                @if(! $includeAnswers)
                    <div class="match-answer-strip" style="margin-top: 6px;">
                        Orden correcto:
                        @foreach($item['sequence_steps'] as $sIdx => $step)
                            <span class="match-slot">[ &nbsp;&nbsp; ]@if($sIdx < count($item['sequence_steps']) - 1) &nbsp;&rarr;@endif</span>
                        @endforeach
                    </div>
                @endif
            @elseif($item['type'] === 'image_choice' && $item['image_options'] !== [])
                <table class="img-grid">
                    @foreach(array_chunk($item['image_options'], 2) as $pair)
                        <tr>
                            @foreach($pair as $opt)
                                @php($markCorrect = $includeAnswers && ! empty($opt['marked_x']))
                                <td class="img-cell {{ $markCorrect ? 'img-cell-correct' : '' }}">
                                    @if(! empty($opt['data_uri']))
                                        <img src="{{ $opt['data_uri'] }}" alt="{{ $opt['filename'] }}">
                                    @endif
                                    <div class="img-caption">
                                        {{ $markCorrect ? '[ X ]' : '[   ]' }} Opción {{ $opt['letter'] }} · pág. {{ $opt['page_number'] }}
                                    </div>
                                </td>
                            @endforeach
                            @if(count($pair) === 1)
                                <td style="border: 0; background: transparent;"></td>
                            @endif
                        </tr>
                    @endforeach
                </table>
            @elseif($item['type'] === 'fill_blank')
                @if(! $includeAnswers)
                    <div class="answer-lines">
                        <div style="font-size: 7.8pt; color: #54717c;">Palabra o frase faltante:</div>
                        <div class="answer-line"></div>
                    </div>
                @endif
            @else
                @if(! $includeAnswers)
                    <div class="answer-lines">
                        <div class="answer-line"></div>
                        <div class="answer-line"></div>
                        <div class="answer-line"></div>
                    </div>
                @endif
            @endif

            @if($includeAnswers && $item['answer'] !== '')
                <div class="answer-key">
                    <strong>Respuesta esperada:</strong> {{ $item['answer'] }}
                </div>
            @endif
        </div>
    @empty
        <div class="q-card">
            Este documento aún no contiene preguntas redactadas. Usa «Generar preguntas con grafo IA» o edita el cuestionario para agregarlas.
        </div>
    @endforelse

    @if($includeAnswers && $total > 0)
        <div class="summary-section">
            <h2 class="summary-title">Resumen rápido · Clave de respuestas</h2>
            <table class="summary-table">
                <thead>
                    <tr>
                        <th style="width: 10%">#</th>
                        <th style="width: 24%">Tipo</th>
                        <th style="width: 66%">Respuesta esperada</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($items as $item)
                        <tr>
                            <td><strong>{{ $item['number'] }}</strong></td>
                            <td>{{ $item['type_label'] }}</td>
                            <td>{{ $item['answer'] !== '' ? $item['answer'] : 'Respuesta abierta según rúbrica docente.' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</body>
</html>
