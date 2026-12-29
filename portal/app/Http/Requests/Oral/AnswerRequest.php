<?php

namespace App\Http\Requests\Oral;

use Illuminate\Foundation\Http\FormRequest;

abstract class AnswerRequest extends FormRequest
{
    protected const REQUIRE_ACTIVE = false;

    public \stdClass $examAttempt;

    public function authorize(AttemptAccess $access): bool
    {
        $this->examAttempt = $access->resolve($this, $this->route('token'));
        abort_if(static::REQUIRE_ACTIVE && ($this->examAttempt->finished_at || $this->examAttempt->suspended_at), 409);

        return true;
    }
}
