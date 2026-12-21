<div style="display:grid;gap:1rem;font-size:.9rem;line-height:1.5">
    @if($hasReader ?? false)
        <a href="{{ route('library.reader', $record->id) }}" target="_blank" rel="noopener"
            style="justify-self:start;padding:.65rem 1rem;border-radius:.6rem;background:#0f766e;color:white;font-weight:600">
            Explorar y buscar en el documento ↗
        </a>
    @endif
    @if($isDocuments && count($items) > 0)
        @if($record->usage_mode === 'physical_exam')
        <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.75rem;padding:.8rem 1rem;border-radius:12px;border:1px solid rgba(20,184,166,.35);background:rgba(20,184,166,.08)">
            <div>
                <strong style="display:block;font-size:.92rem">Documento listo para descargar ({{ count($items) }} {{ count($items) === 1 ? 'pregunta' : 'preguntas' }})</strong>
                <span style="font-size:.8rem;opacity:.8">Formato estructurado listo para imprimir o aplicar en clase.</span>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:.5rem">
                <a href="{{ route('library.questionnaire.pdf', ['material' => $record->id]) }}" style="display:inline-flex;align-items:center;gap:.4rem;padding:.5rem .9rem;border-radius:8px;background:#0d9488;color:#ffffff;font-weight:600;font-size:.82rem;text-decoration:none">
                    Descargar Examen PDF
                </a>
                <a href="{{ route('library.questionnaire.pdf', ['material' => $record->id, 'answers' => 1]) }}" style="display:inline-flex;align-items:center;gap:.4rem;padding:.5rem .9rem;border-radius:8px;border:1px solid rgba(148,163,184,.5);font-weight:600;font-size:.82rem;text-decoration:none;color:inherit">
                    Descargar Guía con respuestas
                </a>
            </div>
        </div>

        @endif
        <div style="display:grid;gap:.85rem">
            @foreach($items as $item)
                <div style="border:1px solid rgba(148,163,184,.35);border-radius:12px;padding:.95rem 1.05rem">
                    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.5rem;margin-bottom:.45rem">
                        <div style="display:flex;align-items:center;gap:.45rem;flex-wrap:wrap">
                            <span style="display:inline-block;padding:.15rem .55rem;border-radius:6px;background:#0d9488;color:#fff;font-weight:700;font-size:.75rem">Pregunta {{ $item['number'] }}</span>
                            <span style="display:inline-block;padding:.15rem .6rem;border-radius:999px;border:1px solid rgba(148,163,184,.45);font-size:.74rem;font-weight:600">{{ $item['type_label'] }}</span>
                        </div>
                        @if(!empty($item['page_ref']))
                            <span style="font-size:.75rem;opacity:.7">Pág. {{ $item['page_ref'] }}</span>
                        @endif
                    </div>

                    <div style="font-weight:600;font-size:.94rem;margin-bottom:.6rem">{{ $item['stem'] }}</div>

                    @if($item['type'] === 'matching' && $item['matching_left'] !== [] && $item['matching_right'] !== [])
                        @php($rows = max(count($item['matching_left']), count($item['matching_right'])))
                        <table style="width:100%;border-collapse:collapse;font-size:.84rem;margin-bottom:.4rem">
                            <thead>
                                <tr>
                                    <th style="text-align:left;padding:.4rem .55rem;border:1px solid rgba(148,163,184,.35);background:rgba(148,163,184,.12)">Columna A</th>
                                    <th style="text-align:left;padding:.4rem .55rem;border:1px solid rgba(148,163,184,.35);background:rgba(148,163,184,.12)">Columna B</th>
                                </tr>
                            </thead>
                            <tbody>
                                @for($r = 0; $r < $rows; $r++)
                                    <tr>
                                        <td style="padding:.4rem .55rem;border:1px solid rgba(148,163,184,.3);vertical-align:top;width:50%">
                                            @if(isset($item['matching_left'][$r]))
                                                <strong>{{ $item['matching_left'][$r]['key'] }}.</strong> {{ $item['matching_left'][$r]['text'] }}
                                            @endif
                                        </td>
                                        <td style="padding:.4rem .55rem;border:1px solid rgba(148,163,184,.3);vertical-align:top;width:50%">
                                            @if(isset($item['matching_right'][$r]))
                                                <strong>{{ $item['matching_right'][$r]['key'] }})</strong> {{ $item['matching_right'][$r]['text'] }}
                                            @endif
                                        </td>
                                    </tr>
                                @endfor
                            </tbody>
                        </table>
                    @elseif($item['type'] === 'multiple_choice' && $item['options'] !== [])
                        <div style="display:grid;gap:.35rem;margin-bottom:.35rem;padding-left:.25rem">
                            @foreach($item['options'] as $opt)
                                <div style="font-size:.86rem"><strong>{{ $opt['key'] }})</strong> {{ $opt['text'] }}</div>
                            @endforeach
                        </div>
                    @elseif($item['type'] === 'true_false')
                        <div style="display:flex;gap:1.25rem;font-size:.84rem;font-weight:600;margin-bottom:.35rem;opacity:.85">
                            <span>[ &nbsp; ] Verdadero</span>
                            <span>[ &nbsp; ] Falso</span>
                        </div>
                    @elseif($item['type'] === 'sequence' && $item['sequence_steps'] !== [])
                        <div style="display:grid;gap:.3rem;margin-bottom:.35rem">
                            @foreach($item['sequence_steps'] as $step)
                                <div style="padding:.35rem .6rem;border-radius:6px;border:1px solid rgba(148,163,184,.3);font-size:.85rem"><strong>[{{ $step['key'] }}]</strong> {{ $step['text'] }}</div>
                            @endforeach
                        </div>
                    @elseif($item['type'] === 'image_choice' && $item['image_options'] !== [])
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:.6rem;margin-bottom:.4rem">
                            @foreach($item['image_options'] as $opt)
                                <div style="border-radius:8px;padding:.5rem;text-align:center;border:{{ !empty($opt['marked_x']) ? '2px solid #0d9488' : '1px solid rgba(148,163,184,.35)' }}">
                                    @if(!empty($opt['url']))
                                        <img src="{{ $opt['url'] }}" alt="{{ $opt['filename'] }}" style="height:92px;width:100%;object-fit:contain;border-radius:6px;margin-bottom:.35rem;background:rgba(148,163,184,.08)" />
                                    @endif
                                    <div style="font-size:.76rem;font-weight:600">{{ !empty($opt['marked_x']) ? '[X]' : '[ ]' }} Opción {{ $opt['letter'] }} · pág. {{ $opt['page_number'] }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($item['answer'] !== '')
                        <div style="margin-top:.55rem;padding:.55rem .75rem;border-radius:8px;border-left:3px solid #0d9488;background:rgba(13,148,136,.09);font-size:.84rem">
                            <strong>Respuesta esperada:</strong> {{ $item['answer'] }}
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        <div style="white-space:pre-wrap">{{ $record->body ?: 'Documento indexado sin preguntas directas. Usa «Generar preguntas con grafo IA» arriba para crear cuestionarios por capítulo.' }}</div>
    @endif

    @if($isDocuments && $sections->isNotEmpty())
        <div style="padding-top:.75rem;border-top:1px solid rgba(148,163,184,.3)">
            <strong>Índice del documento · vista previa</strong>
            <ul style="margin:.4rem 0 0;padding-left:1rem;display:grid;gap:.2rem;font-size:.8rem;opacity:.85">
                @foreach($sections as $sec)
                    <li style="{{ $sec->level > 1 ? 'margin-left:1rem' : 'font-weight:600' }}">{{ $sec->title }} (págs. {{ (int) $sec->page_start }}–{{ (int) $sec->page_end }} · ~{{ (int) $sec->token_estimate }} tokens)</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($isDocuments && $images->isNotEmpty())
        <div style="padding-top:.75rem;border-top:1px solid rgba(148,163,184,.3)">
            <strong>Figuras extraídas del documento por LlamaParse ({{ (int) $record->images_count }})</strong>
            <div style="margin-top:.5rem;display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:.6rem">
                @foreach($images as $img)
                    <div style="border:1px solid rgba(148,163,184,.3);border-radius:8px;padding:.45rem;font-size:.75rem">
                        <img src="{{ route('library.image', ['image' => $img->id]) }}" alt="{{ $img->filename }}" style="height:88px;width:100%;object-fit:contain;border-radius:6px;margin-bottom:.3rem;background:rgba(148,163,184,.08)" />
                        <div style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600">Pág. {{ (int) $img->page_number }} · {{ $img->filename }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</div>
