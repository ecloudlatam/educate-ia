<?php

namespace App\Http\Requests\Oral;

final class CheckPresenceRequest extends AnswerRequest
{
    protected const REQUIRE_ACTIVE = true;

    public function rules(): array
    {
        return ['frame' => 'required|file|mimes:jpg,jpeg|max:500'];
    }
}
