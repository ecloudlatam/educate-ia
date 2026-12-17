<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class OralResults
{
    public function sync(int $attempt): bool
    {
        $record = DB::table('attempts')->whereNotNull('finished_at')->find($attempt);
        if (! $record || ! config('exam.internal_token')) {
            return false;
        }
        $exam = DB::table('exams')->find($record->exam_id);
        $calls = DB::table('oral_calls')->where('attempt_id', $attempt)->get()->keyBy('conversation_id');
        $groups = DB::table('answers')->where('attempt_id', $attempt)->orderBy('position')->get()->groupBy('conversation_id');
        foreach ($groups as $id => $answers) {
            if (! $answers->contains(fn ($row) => $row->transcript === null)) {
                continue;
            }
            try {
                $response = Http::baseUrl(config('exam.agents_url'))->withToken(config('exam.internal_token'))->timeout(20)
                    ->get('/transcript/'.rawurlencode($id), ['binding' => $answers->first()->conversation_binding]);
            } catch (ConnectionException) {
                return false;
            }
            if (! $response->successful() || ! is_string($response->json('text'))) {
                return false;
            }
            $call = $calls->get($id);
            if ($call && $exam->branch_id && $response->json('branch') !== $exam->branch_id) {
                return false;
            }
            DB::transaction(function () use ($answers, $call, $response, $attempt, $groups) {
                foreach ($answers as $answer) {
                    $text = $response->json('text');
                    if ($call) {
                        $text = collect($response->json('entries'))->filter(function ($row) use ($call, $answer) {
                            if (! is_numeric($row['at'] ?? null)) {
                                return false;
                            }
                            $time = $call->started_at + $row['at'];

                            return $time >= $answer->started_at - 1 && $time <= $answer->closed_at;
                        })->pluck('text')->implode("\n");
                    }
                    DB::table('answers')->where('id', $answer->id)->update(['transcript' => $text]);
                }
                $score = $response->json('score');
                $reason = $response->json('reason');
                if ($call && $groups->count() === 1 && is_int($score) && $score >= 0 && $score <= 100 && is_string($reason) && filled($reason)) {
                    DB::table('attempts')->where('id', $attempt)->update(['suggested_grade' => $score, 'suggestion' => $reason]);
                }
            });
        }

        return true;
    }
}
