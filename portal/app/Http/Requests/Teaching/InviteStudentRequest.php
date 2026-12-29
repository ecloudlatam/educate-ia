<?php

namespace App\Http\Requests\Teaching;

final class InviteStudentRequest extends TeachingRequest
{
    public function rules(): array
    {
        return ['student' => 'required|integer'];
    }
}
