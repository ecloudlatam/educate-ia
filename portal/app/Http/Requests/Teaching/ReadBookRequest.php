<?php

namespace App\Http\Requests\Teaching;

final class ReadBookRequest extends TeachingRequest
{
    public function rules(): array
    {
        return [
            'q' => 'nullable|string|max:160',
            'page' => 'nullable|integer|min:1',
            'offset' => 'nullable|integer|min:0',
        ];
    }
}
