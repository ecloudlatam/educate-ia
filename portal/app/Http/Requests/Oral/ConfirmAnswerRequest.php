<?php

namespace App\Http\Requests\Oral;

final class ConfirmAnswerRequest extends AnswerRequest
{
    public function rules(): array
    {
        return ['position' => 'required|integer|min:0', 'conversationId' => 'required|string|max:100'];
    }
}
