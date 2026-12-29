<?php

namespace App\Http\Requests\Teaching;

final class ExamReportRequest extends TeachingRequest
{
    public function rules(): array
    {
        return [
            'cedula' => ['nullable', 'string', 'max:32'],
            'month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'exam_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:all,finished,suspended,pending'],
        ];
    }
}
