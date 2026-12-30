<?php

namespace App\Study\Application;

use App\Documents\Application\BuildDocumentIndex;
use App\Documents\Application\Ports\IndexQueries;
use App\Study\Application\Ports\PlanningAgent;
use App\Study\Application\Ports\PlanStore;
use App\Study\Domain\PlanRevision;
use App\Study\Domain\StudyRetrieval;

final readonly class PlanConversation
{
    public const METHODOLOGIES = [
        'erca' => 'ERCA (Experiencia, Reflexión, Conceptualización, Aplicación)',
    ];

    public function __construct(private IndexQueries $indexer, private BuildDocumentIndex $builder,
        private PlanStore $store, private PlanningAgent $agent, private Ports\StudyDispatch $dispatch) {}

    public function createPlan(object $user, int $materialId, string $methodology, ?string $title, string $threadId): int
    {
        if (! isset(self::METHODOLOGIES[$methodology])) {
            $methodology = 'erca';
        }

        $source = $this->store->source($user->institution_id, $materialId);

        if (! $source || $source->kind !== 'questions' || $source->parse_job || ! in_array($source->usage_mode, [null, 'source_document'], true)) {
            throw new \RuntimeException('No se encontró el documento fuente en tu biblioteca.');
        }

        $this->ensureIndexed($materialId, $source);

        $sections = $this->store->loadSections($materialId);
        $pageCount = max(1, (int) ($source->page_count ?? 1));
        $sampleSlice = $this->indexer->slice($materialId, [], 1, min($pageCount, 8));
        $sampleExcerpt = trim((string) ($sampleSlice['text'] ?? ''));
        if ($sampleExcerpt === '') {
            $sampleExcerpt = $this->indexer->hasAnalysis($materialId)
                ? $this->store->sample($materialId)
                : mb_substr(trim((string) ($source->document ?: $source->body)), 0, 12000);
        }

        $payload = [
            'material_id' => $materialId,
            'book_title' => (string) $source->title,
            'methodology' => $methodology,
            'page_count' => $pageCount,
            'sections' => $sections,
            'sample_excerpt' => $sampleExcerpt,
            'thread_id' => $threadId,
        ];

        $planTitle = trim((string) $title) !== ''
            ? mb_substr(trim((string) $title), 0, 200)
            : mb_substr('Plan '.strtoupper($methodology).' · '.$source->title, 0, 200);

        if ($this->dispatch->enabled()) {
            return $this->dispatch->start($user, $source, $planTitle, $payload);
        }
        $response = $this->agent->overview($payload);
        $id = $this->store->create($user, $source, $materialId, $planTitle, $methodology, $threadId, $response);
        $this->store->recordConsumptionLogs($response['consumption_logs'] ?? [], $user, $materialId, $source->group_id ?? null);

        return $id;
    }

    public function sendMessage(object $plan, object $user, string $userMessage, array $images = []): void
    {
        $cleanMessage = trim($userMessage);
        if ($images && $cleanMessage === '') {
            $cleanMessage = 'Explica las imágenes y busca las páginas relacionadas en este libro.';
        }
        if ($cleanMessage === '') {
            throw new \RuntimeException('Escribe un mensaje para continuar la conversación.');
        }

        $source = $this->store->source($user->institution_id, $plan->material_id);

        if (! $source) {
            throw new \RuntimeException('El libro asociado a este plan ya no está disponible.');
        }

        $history = $this->store->history($plan->id);
        $route = $images ? 'planning' : StudyRetrieval::route($cleanMessage);
        $pageCount = max(1, (int) ($source->page_count ?? 1));
        $sections = $availableImages = [];
        $sliceExcerpt = '';
        $partial = false;
        if ($route !== 'history') {
            $this->ensureIndexed((int) $plan->material_id, $source);
            $sections = $this->store->loadSections((int) $plan->material_id);
            if ($route === 'planning') {
                $sliceExcerpt = $this->resolveCurrentSliceText($plan);
                $availableImages = $this->store->loadAvailableImages($plan);
            } else {
                [$sliceExcerpt,$partial] = (new RetrieveStudyEvidence($this->store))->execute($plan->material_id, $cleanMessage, $sections, $route);
                if ($sliceExcerpt === '' && ! array_filter(StudyRetrieval::targets($cleanMessage, $sections, $route))) {
                    if (! empty($plan->command_id)) {
                        throw new \RuntimeException('Hay una respuesta pendiente.');
                    }
                    $this->store->commitTurn($plan, $cleanMessage, [], 'No encontré evidencia suficiente en el libro. Indica el número de capítulo, una página o palabras del texto.', ['retrieval' => $route, 'evidence' => 'missing']);

                    return;
                }
            }
        }

        $basePayload = [
            'material_id' => (int) $plan->material_id,
            'book_title' => (string) $source->title,
            'methodology' => (string) $plan->methodology,
            'stage' => (string) $plan->stage,
            'page_count' => $pageCount,
            'sections' => $sections,
            'page_start' => $plan->page_start,
            'page_end' => $plan->page_end,
            'section_ids' => $plan->section_ids ?? [],
            'book_summary' => (string) ($plan->book_summary ?? ''),
            'scope_summary' => (string) ($plan->scope_summary ?? ''),
            'slice_excerpt' => $sliceExcerpt,
            'current_plan' => $plan->plan_json,
            'available_images' => $availableImages,
            'history' => $history,
            'user_message' => $cleanMessage,
            'retrieval' => $route,
            'partial_evidence' => $partial,
            'resolved_scope' => false,
            'thread_id' => (string) $plan->thread_id,
        ];

        if ($images) {
            $basePayload['chat_images'] = $images;
            $basePayload['passages'] = $this->store->passages($plan->material_id);
        }
        if ($this->dispatch->enabled()) {
            $this->dispatch->queueTurn($plan, $user, $basePayload);

            return;
        }
        $this->applyTurn($plan, $user, $basePayload, $this->agent->turn($basePayload));
    }

    public function applyTurn(object $plan, object $user, array $basePayload, array $response, int $previousTokens = 0): ?array
    {
        $cleanMessage = $basePayload['user_message'];
        if (! empty($basePayload['chat_images'])) {
            $cleanMessage .= ' · '.count($basePayload['chat_images']).' imagen(es) adjunta(s)';
        }
        $this->store->recordConsumptionLogs($response['consumption_logs'] ?? [], $user, (int) $plan->material_id, $plan->group_id);
        if (($basePayload['retrieval'] ?? 'planning') !== 'planning') {
            $tokens = $previousTokens + (int) ($response['total_tokens'] ?? 0);
            $reviewed = in_array($basePayload['retrieval'], ['single', 'multi'], true);
            $passed = ($response['review_passed'] ?? false) === true;
            $retry = ($basePayload['review_retry'] ?? false);
            $reply = trim($response['assistant_message'] ?? '');
            if ($reviewed && ! $passed) {
                if (! $retry) {
                    $keywords = mb_substr(trim((string) ($response['retry_keywords'] ?? '')), 0, 200);
                    [$excerpt,$partial] = (new RetrieveStudyEvidence($this->store))->execute(
                        $plan->material_id, $cleanMessage, $basePayload['sections'], $basePayload['retrieval'], $keywords
                    );
                    if ($excerpt !== '') {
                        $next = [...$basePayload, 'slice_excerpt' => $excerpt, 'partial_evidence' => $partial, 'review_retry' => true];
                        if ($this->dispatch->enabled()) {
                            return [$next, $tokens];
                        }

                        return $this->applyTurn($plan, $user, $next, $this->agent->turn($next), $tokens);
                    }
                }
                $reply = 'No encontré evidencia suficiente en el libro. Indica el capítulo o una página para precisar la búsqueda.';
            } elseif ($reply === '') {
                throw new \RuntimeException('Sin respuesta del agente.');
            } elseif ($basePayload['partial_evidence'] ?? false) {
                $reply = "No pude verificar todos los apartados solicitados.\n\n".$reply;
            }
            $this->store->commitTurn($plan, $cleanMessage, ['total_tokens' => $plan->total_tokens + $tokens], $reply,
                ['retrieval' => $basePayload['retrieval'], 'stage' => $plan->stage, 'review_retry' => $retry, 'review_passed' => $reviewed ? $passed : null]);

            return null;
        }
        $turnTokens = $previousTokens + (int) ($response['total_tokens'] ?? 0);
        $resolvedPageStart = $basePayload['page_start'];
        $resolvedPageEnd = $basePayload['page_end'];
        $resolvedSectionIds = $basePayload['section_ids'];

        if (! $basePayload['resolved_scope'] && ($response['action'] ?? 'reply') === 'fetch_scope') {
            $reqPageStart = isset($response['page_start']) ? (int) $response['page_start'] : null;
            $reqPageEnd = isset($response['page_end']) ? (int) $response['page_end'] : null;
            $reqSectionIds = array_values(array_map('intval', $response['section_ids'] ?? []));

            $slice = $this->indexer->slice(
                (int) $plan->material_id,
                $reqSectionIds,
                $reqPageStart,
                $reqPageEnd,
            );

            $sliceText = trim((string) ($slice['text'] ?? ''));
            if ($sliceText === '') {
                $this->store->commitTurn($plan, $cleanMessage, ['total_tokens' => $plan->total_tokens + $turnTokens],
                    'No encontré contenido indexado en ese rango de páginas o unidad. Revisa el índice del libro e indícame otro rango.',
                    ['stage' => $plan->stage, 'tokens' => $turnTokens]);

                return null;
            }

            $resolvedPageStart = (int) ($slice['page_start'] ?? $reqPageStart ?? 1);
            $resolvedPageEnd = (int) ($slice['page_end'] ?? $reqPageEnd ?? $resolvedPageStart);
            $resolvedSectionIds = $reqSectionIds;

            $secondPayload = [
                ...$basePayload,
                'page_start' => $resolvedPageStart,
                'page_end' => $resolvedPageEnd,
                'section_ids' => $resolvedSectionIds,
                'slice_excerpt' => $sliceText,
                'resolved_scope' => true,
            ];
            unset($secondPayload['passages']);

            if ($this->dispatch->enabled()) {
                return [$secondPayload, $turnTokens];
            }

            return $this->applyTurn($plan, $user, $secondPayload, $this->agent->turn($secondPayload), $turnTokens);
        }

        [$changes, $meta] = PlanRevision::resolve($plan, $response, $resolvedPageStart, $resolvedPageEnd, $resolvedSectionIds, $turnTokens);
        $this->store->commitTurn($plan, $cleanMessage, $changes, (string) ($response['assistant_message'] ?? ''), $meta);

        return null;
    }

    private function ensureIndexed(int $materialId, object $source): void
    {
        if (! $this->indexer->hasAnalysis($materialId) && ! $this->store->hasChunks($materialId)) {
            $seedText = trim((string) ($source->document ?: $source->body));
            if ($seedText !== '') {
                $this->builder->indexPlainText($materialId, $seedText);
            }
        }
    }

    private function resolveCurrentSliceText(object $plan): string
    {
        if ($plan->page_start === null && empty($plan->section_ids)) {
            return '';
        }

        $slice = $this->indexer->slice(
            (int) $plan->material_id,
            array_values(array_map('intval', $plan->section_ids ?? [])),
            $plan->page_start,
            $plan->page_end,
        );

        return trim((string) ($slice['text'] ?? ''));
    }
}
