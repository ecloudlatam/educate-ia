<?php

namespace App\Questions\Infrastructure;

use App\Questions\Application\GenerateQuestionnaire;
use App\Questions\Application\Ports\GenerationNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class RelayQuestionMessages
{
    public function __construct(private QuestionStreams $streams, private LangGraphQuestions $codec,
        private GenerateQuestionnaire $generator, private DatabaseGenerationQueue $queue, private GenerationNotifier $notifier) {}

    public function execute(): void
    {
        foreach (DB::table('question_outbox')->where('created_at', '<', now()->subHour())->limit(50)->pluck('id') as $id) {
            $this->consume($id, null);
        }
        foreach ($this->streams->receive() as $key => $message) {
            $id = $message['id'] ?? '';
            if (Str::isUuid($id)) {
                $payload = json_decode($message['payload'] ?? '', true);
                $this->consume($id, ($message['event'] ?? null) === 'questions.generated' && is_array($payload) ? $payload : null);
            }
            $this->streams->acknowledge($key);
        }
        foreach (DB::table('question_outbox')->whereNull('published_at')->orderBy('created_at')->limit(20)->get() as $row) {
            $request = Crypt::decrypt($row->snapshot);
            try {
                $this->queue->authorize($request->config);
                $payload = $this->codec->payload($request);
            } catch (QueryException $error) {
                throw $error;
            } catch (\Exception $error) {
                report($error);
                $this->consume($row->id, null);

                continue;
            }
            $this->streams->publish($row->id, $payload, Carbon::parse($row->created_at)->addHour()->timestamp);
            DB::table('question_outbox')->where('id', $row->id)->update(['published_at' => now()]);
        }
    }

    private function consume(string $id, ?array $payload): void
    {
        DB::transaction(function () use ($id, $payload) {
            $row = DB::table('question_outbox')->where('id', $id)->lockForUpdate()->first();
            if (! $row) {
                return;
            }
            $request = Crypt::decrypt($row->snapshot);
            $config = $request->config;
            $materialId = null;
            if ($payload !== null) {
                try {
                    $this->queue->authorize($config);
                    $result = $this->codec->decode($request, $payload);
                    $materialId = $this->generator->complete($request, $result)['material_id'];
                } catch (QueryException $error) {
                    throw $error;
                } catch (\Throwable $error) {
                    report($error);
                }
            }
            if ($materialId === null) {
                $this->queue->failed($row->generation_id);
            }
            DB::table('question_outbox')->where('id', $id)->delete();
            DB::afterCommit(fn () => $this->notifier->notify($config['institution_id'], $config['user_id'], $row->generation_id,
                $materialId === null ? 'failed' : 'completed', $config['title'], $materialId));
        });
    }
}
