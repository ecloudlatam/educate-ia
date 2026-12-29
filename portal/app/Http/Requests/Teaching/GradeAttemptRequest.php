<?php

namespace App\Http\Requests\Teaching;

use App\Teaching\Application\ReviewTeaching;

final class GradeAttemptRequest extends TeachingRequest
{
    public object $record;

    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }
        $this->record = $this->container->make(ReviewTeaching::class)->attempt($this->user(), (int) $this->route('attempt')) ?? abort(404);

        return true;
    }

    public function rules(): array
    {
        return ['grade' => 'required|integer|min:0|max:100', 'feedback' => 'nullable|string|max:12000'];
    }
}
