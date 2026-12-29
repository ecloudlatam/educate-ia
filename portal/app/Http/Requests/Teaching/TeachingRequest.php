<?php

namespace App\Http\Requests\Teaching;

use Illuminate\Foundation\Http\FormRequest;

class TeachingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->mayUseWorkspace('teacher') || $this->user()?->mayUseWorkspace('representative');
    }
}
