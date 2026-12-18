<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class QuestionnaireFormatter
{
    public const TYPE_LABELS = [
        'matching' => 'Relacionar columnas',
        'multiple_choice' => 'Opción múltiple',
        'true_false' => 'Verdadero o Falso',
        'fill_blank' => 'Completar espacios',
        'sequence' => 'Ordenamiento secuencial',
        'image_choice' => 'Selección visual',
        'open_ended' => 'Pregunta abierta',
    ];

    /**
     * Convierte un Material (generado por grafo IA o manual/importado) en una lista estructurada
     * de preguntas listas para mostrar en tarjeta o exportar a documento PDF imprimible.
     *
     * @return list<array<string, mixed>>
     */
    public function items(object $material, bool $embedImagesForPdf = false): array
    {
        $details = ! empty($material->details)
            ? (json_decode((string) $material->details, true) ?: [])
            : [];
        $graphItems = is_array($details['graph_items'] ?? null) ? $details['graph_items'] : [];

        $bodyLines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', (string) ($material->body ?? '')) ?: []),
            fn (string $line): bool => $line !== ''
        ));
        $expectedLines = array_values(array_map(
            'trim',
            preg_split('/\R/u', (string) ($material->expected ?? '')) ?: []
        ));

        $result = [];
        if ($graphItems !== [] && count($graphItems) === count($bodyLines)) {
            foreach ($graphItems as $idx => $raw) {
                if (! is_array($raw)) {
                    continue;
                }
                $question = $bodyLines[$idx] ?? trim((string) ($raw['compiled_question'] ?? ''));
                $answer = $expectedLines[$idx] ?? trim((string) ($raw['compiled_answer'] ?? ''));
                $type = (string) ($raw['type'] ?? $this->inferType($question));
                $result[] = $this->formatItem(
                    number: $idx + 1,
                    type: $type,
                    rawQuestion: $question,
                    rawAnswer: $answer,
                    explicitOptions: is_array($raw['options'] ?? null) ? $raw['options'] : [],
                    imageOptions: is_array($raw['image_options'] ?? null) ? $raw['image_options'] : [],
                    pageRef: isset($raw['page_ref']) && is_numeric($raw['page_ref']) ? (int) $raw['page_ref'] : null,
                    embedImagesForPdf: $embedImagesForPdf,
                );
            }

            return $result;
        }

        foreach ($bodyLines as $idx => $line) {
            $answer = $expectedLines[$idx] ?? '';
            $type = $this->inferType($line);
            $result[] = $this->formatItem(
                number: $idx + 1,
                type: $type,
                rawQuestion: $line,
                rawAnswer: $answer,
                explicitOptions: [],
                imageOptions: [],
                pageRef: null,
                embedImagesForPdf: $embedImagesForPdf,
            );
        }

        return $result;
    }

    private function inferType(string $text): string
    {
        if (preg_match('/^(?:relacione|relaciona|una\s+con\s+l[ií]nea|emparej)/iu', $text)
            || (preg_match('/\b1[.)]\s+/u', $text) && preg_match('/\b(?:opciones?\s*:|a\))\s*/iu', $text))) {
            return 'matching';
        }
        if (preg_match('/(?:verdadero\s+o\s+falso|\(v\s*\/\s*f\))/iu', $text)) {
            return 'true_false';
        }
        if (preg_match('/\bA\)\s+.+?\bB\)\s+/u', $text)) {
            return 'multiple_choice';
        }
        if (preg_match('/\[A\]\s*.+?\[B\]\s*/u', $text)) {
            return 'sequence';
        }
        if (str_contains($text, '_____') || str_contains($text, '___')) {
            return 'fill_blank';
        }

        return 'open_ended';
    }

    /**
     * @param  list<string>  $explicitOptions
     * @param  list<array<string, mixed>>  $imageOptions
     * @return array<string, mixed>
     */
    private function formatItem(
        int $number,
        string $type,
        string $rawQuestion,
        string $rawAnswer,
        array $explicitOptions,
        array $imageOptions,
        ?int $pageRef,
        bool $embedImagesForPdf,
    ): array {
        $type = array_key_exists($type, self::TYPE_LABELS) ? $type : 'open_ended';
        $answer = $rawAnswer === '-' ? '' : trim($rawAnswer);

        $item = [
            'number' => $number,
            'type' => $type,
            'type_label' => self::TYPE_LABELS[$type],
            'stem' => $rawQuestion,
            'options' => [],
            'matching_left' => [],
            'matching_right' => [],
            'sequence_steps' => [],
            'image_options' => [],
            'answer' => $answer,
            'page_ref' => $pageRef,
        ];

        if ($type === 'matching') {
            $parsed = $this->parseMatching($rawQuestion);
            $item['stem'] = $parsed['stem'];
            $item['matching_left'] = $parsed['left'];
            $item['matching_right'] = $parsed['right'];
        } elseif ($type === 'multiple_choice') {
            $parsed = $this->parseMultipleChoice($rawQuestion, $explicitOptions);
            $item['stem'] = $parsed['stem'];
            $item['options'] = $parsed['options'];
        } elseif ($type === 'sequence') {
            $parsed = $this->parseSequence($rawQuestion, $explicitOptions);
            $item['stem'] = $parsed['stem'];
            $item['sequence_steps'] = $parsed['steps'];
        } elseif ($type === 'true_false') {
            $item['stem'] = trim((string) preg_replace(
                '/^(?:indique|indica|determine|determina|señale|señala)\s+si\s+la\s+siguiente\s+afirmaci[oó]n\s+es\s+verdadero\s+o\s+falso\s*:\s*/iu',
                '',
                $rawQuestion
            ));
        }

        if ($imageOptions !== []) {
            $item['type'] = 'image_choice';
            $item['type_label'] = self::TYPE_LABELS['image_choice'];
            $item['image_options'] = $this->hydrateImages($imageOptions, $embedImagesForPdf);
        }

        return $item;
    }

    /**
     * @return array{stem: string, left: list<array{key: string, text: string}>, right: list<array{key: string, text: string}>}
     */
    private function parseMatching(string $text): array
    {
        $stem = $text;
        $leftBlock = '';
        $rightBlock = '';

        if (preg_match('/^(.*?)(?:\s+|\:\s*)(1\.\s+.+?)(?:\.?\s*Opciones\s*:\s*|\s+(?=a\)\s+))(.*)$/iu', $text, $m)) {
            $stem = rtrim(trim($m[1]), ':').':';
            $leftBlock = trim($m[2]);
            $rightBlock = trim($m[3]);
        }

        $left = [];
        if ($leftBlock !== '' && preg_match_all('/(\d+)\.\s*(.+?)(?=(?:,\s*\d+\.|\s+\d+\.|$))/u', $leftBlock, $lm, PREG_SET_ORDER)) {
            foreach ($lm as $row) {
                $left[] = ['key' => $row[1], 'text' => rtrim(trim($row[2]), ',.; ')];
            }
        }

        $right = [];
        if ($rightBlock !== '' && preg_match_all('/([a-zA-Z])\)\s*(.+?)(?=(?:,\s*[a-zA-Z]\)|\s+[a-zA-Z]\)|$))/u', $rightBlock, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $row) {
                $right[] = ['key' => strtolower($row[1]), 'text' => rtrim(trim($row[2]), ',.; ')];
            }
        }

        if ($left === [] || $right === []) {
            return ['stem' => $text, 'left' => [], 'right' => []];
        }

        return ['stem' => $stem, 'left' => $left, 'right' => $right];
    }

    /**
     * @param  list<string>  $explicitOptions
     * @return array{stem: string, options: list<array{key: string, text: string}>}
     */
    private function parseMultipleChoice(string $text, array $explicitOptions): array
    {
        $stem = $text;
        $options = [];

        if (preg_match('/^(.*?)\s+(A\)\s+.+)$/u', $text, $m)) {
            $stem = trim($m[1]);
            $optsText = trim($m[2]);
            if (preg_match_all('/([A-E])\)\s*(.+?)(?=(?:\s+[A-E]\)\s+|$))/u', $optsText, $om, PREG_SET_ORDER)) {
                foreach ($om as $row) {
                    $options[] = ['key' => $row[1], 'text' => trim($row[2])];
                }
            }
        }

        if ($options === [] && $explicitOptions !== []) {
            $letters = ['A', 'B', 'C', 'D', 'E'];
            foreach (array_values($explicitOptions) as $idx => $opt) {
                $clean = trim((string) $opt);
                if (preg_match('/^([A-E])[).:\-]\s*(.+)$/u', $clean, $om)) {
                    $options[] = ['key' => strtoupper($om[1]), 'text' => trim($om[2])];
                } else {
                    $options[] = ['key' => $letters[$idx] ?? (string) ($idx + 1), 'text' => $clean];
                }
            }
        }

        return ['stem' => $stem, 'options' => $options];
    }

    /**
     * @param  list<string>  $explicitOptions
     * @return array{stem: string, steps: list<array{key: string, text: string}>}
     */
    private function parseSequence(string $text, array $explicitOptions): array
    {
        $stem = $text;
        $steps = [];

        if (preg_match('/^(.*?)\s+(\[A\]\s*.+)$/u', $text, $m)) {
            $stem = trim($m[1]);
            $rest = trim($m[2]);
            if (preg_match_all('/\[([A-F])\]\s*(.+?)(?=(?:\s*\[[A-F]\]|$))/u', $rest, $sm, PREG_SET_ORDER)) {
                foreach ($sm as $row) {
                    $steps[] = ['key' => $row[1], 'text' => rtrim(trim($row[2]), ',; ')];
                }
            }
        }

        if ($steps === [] && $explicitOptions !== []) {
            $letters = ['A', 'B', 'C', 'D', 'E', 'F'];
            foreach (array_values($explicitOptions) as $idx => $opt) {
                $steps[] = ['key' => $letters[$idx] ?? (string) ($idx + 1), 'text' => trim((string) $opt)];
            }
        }

        return ['stem' => $stem, 'steps' => $steps];
    }

    /**
     * @param  list<array<string, mixed>>  $imageOptions
     * @return list<array<string, mixed>>
     */
    private function hydrateImages(array $imageOptions, bool $embedImagesForPdf): array
    {
        $hydrated = [];
        $ids = array_values(array_filter(array_map(fn ($o) => (int) ($o['image_id'] ?? 0), $imageOptions)));
        $records = $ids !== []
            ? DB::table('book_images')->whereIn('id', $ids)->get()->keyBy('id')
            : collect();

        foreach ($imageOptions as $idx => $opt) {
            $id = (int) ($opt['image_id'] ?? 0);
            $rec = $records->get($id);
            $dataUri = null;
            if ($embedImagesForPdf && $rec && Storage::disk('local')->exists($rec->storage_path)) {
                $bytes = Storage::disk('local')->get($rec->storage_path);
                if ($bytes) {
                    $mime = $rec->mime_type ?: 'image/png';
                    $dataUri = 'data:'.$mime.';base64,'.base64_encode($bytes);
                }
            }
            $hydrated[] = [
                'image_id' => $id,
                'slot' => (string) ($opt['slot'] ?? ('IMG_'.($idx + 1))),
                'letter' => chr(65 + $idx),
                'page_number' => (int) ($opt['page_number'] ?? ($rec->page_number ?? 1)),
                'filename' => (string) ($opt['filename'] ?? ($rec->filename ?? 'figura.png')),
                'marked_x' => ! empty($opt['marked_x']),
                'data_uri' => $dataUri,
                'url' => $id > 0 ? route('library.image', ['image' => $id]) : null,
            ];
        }

        return $hydrated;
    }
}
