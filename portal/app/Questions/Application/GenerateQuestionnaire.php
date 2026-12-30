<?php

namespace App\Questions\Application;

use App\Documents\Application\BuildDocumentIndex;
use App\Documents\Application\Ports\IndexQueries;
use App\Questions\Application\Ports\QuestionGenerator;
use App\Questions\Application\Ports\QuestionStore;
use App\Questions\Domain\QuestionPolicy;

final readonly class GenerateQuestionnaire
{
    public function __construct(private QuestionStore $store, private QuestionGenerator $generator,
        private IndexQueries $indexer, private BuildDocumentIndex $builder) {}

    public function execute(array $config): array
    {
        $request = $this->prepare($config);

        return $this->complete($request, $this->generator->generate($request));
    }

    public function prepare(array $config): GenerationRequest
    {
        $sourceId = (int) $config['source_material_id'];

        $source = $this->store->source((int) $config['institution_id'], $sourceId);
        if (! $source || $source->kind !== 'questions' || $source->parse_job || ! in_array($source->usage_mode, [null, 'source_document'], true)) {
            throw new \RuntimeException('No se encontró el documento fuente en la biblioteca.');
        }

        if (! $this->indexer->hasAnalysis($sourceId) && ! $this->store->hasChunks($sourceId)) {
            $seedText = trim((string) ($source->document ?: $source->body));
            if ($seedText !== '') {
                $this->builder->indexPlainText($sourceId, $seedText);
            }
        }

        $slice = $this->indexer->slice(
            $sourceId,
            array_map('intval', $config['section_ids'] ?? []),
            isset($config['page_start']) && $config['page_start'] !== '' ? (int) $config['page_start'] : null,
            isset($config['page_end']) && $config['page_end'] !== '' ? (int) $config['page_end'] : null,
        );

        if (trim($slice['text']) === '') {
            throw new \RuntimeException('El rango de capítulos o páginas elegido no contiene texto indexado.');
        }

        [$selectedTypes, $perType, $questionsByType, $usageMode] = QuestionPolicy::selection($config);
        $groupId = $config['group_id'] ?? $source->group_id;
        $sectionTitles = array_map(fn (object $s): string => (string) $s->title, $slice['sections']);
        $contextExcerpt = $this->boundedContext($slice['chunks'], $slice['text'], 52000);

        return new GenerationRequest($source, $slice, $sectionTitles, $contextExcerpt, $selectedTypes,
            $perType, $questionsByType, $usageMode, $groupId, $config);
    }

    public function complete(GenerationRequest $request, GeneratedQuestions $result): array
    {
        $usageMode = $request->usageMode;
        QuestionPolicy::validate($usageMode, $result->items);
        $questions = $answers = [];
        foreach ($result->items as $item) {
            $questions[] = QuestionPolicy::singleLine((string) ($item['compiled_question'] ?? ''), 490);
            $answers[] = QuestionPolicy::singleLine((string) ($item['compiled_answer'] ?? '-'), 900);
        }
        $ids = $this->store->save($request, $result, implode("\n", $questions), implode("\n", $answers));

        return $ids + ['questions_count' => count($questions), 'total_tokens' => $result->totalTokens,
            'langsmith_run_id' => $result->runId, 'traces' => $result->traces];
    }

    /**
     * @param  list<object>  $chunks
     */
    private function boundedContext(array $chunks, string $rawText, int $maxChars): string
    {
        if (mb_strlen($rawText) <= $maxChars || count($chunks) <= 2) {
            return mb_substr($rawText, 0, $maxChars);
        }

        $avgLen = max(400, (int) ceil($maxChars / min(count($chunks), 24)));
        $targetCount = max(4, (int) floor($maxChars / $avgLen));
        $step = max(1.0, count($chunks) / $targetCount);

        $selected = [];
        $usedIndices = [];
        for ($i = 0; $i < $targetCount; $i++) {
            $idx = min(count($chunks) - 1, (int) floor($i * $step));
            if (isset($usedIndices[$idx])) {
                continue;
            }
            $usedIndices[$idx] = true;
            $chunk = $chunks[$idx];
            $header = $chunk->heading_path ? " [{$chunk->heading_path}]" : '';
            $selected[] = "[Página {$chunk->page_number}{$header}]\n{$chunk->content}";
        }

        return mb_substr(implode("\n\n", $selected), 0, $maxChars);
    }
}
