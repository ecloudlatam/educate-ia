<?php

namespace App\Http\Requests\Teaching;

final class RegisterStudentRequest extends TeachingRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:255',
            'reference' => 'required|image|mimes:jpeg,png|max:4096',
        ];
    }
}
