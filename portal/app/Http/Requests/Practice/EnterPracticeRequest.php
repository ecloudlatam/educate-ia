<?php

namespace App\Http\Requests\Practice;

use Illuminate\Foundation\Http\FormRequest;

final class EnterPracticeRequest extends FormRequest
{
    public function rules(): array
    {
        return ['cedula' => ['required', 'string', 'regex:/^[0-9]{10}$/D'], 'consent' => 'accepted'];
    }
}
