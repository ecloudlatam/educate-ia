<?php

namespace App\Http\Requests\Oral;

final class StartAnswerRequest extends AnswerRequest
{
    public function rules(): array
    {
        return [
            'position' => 'required|integer|min:0',
            'conversationId' => 'required|string|max:100|regex:/^[a-zA-Z0-9_-]+$/',
            'elapsed' => 'nullable|integer|min:0|max:3600',
        ];
    }
}
