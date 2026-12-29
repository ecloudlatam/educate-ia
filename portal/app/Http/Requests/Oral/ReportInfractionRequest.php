<?php

namespace App\Http\Requests\Oral;

final class ReportInfractionRequest extends AnswerRequest
{
    protected const REQUIRE_ACTIVE = true;

    public function rules(): array
    {
        return [
            'kind' => 'required|string|in:tab_switch,window_blur',
        ];
    }
}
