<?php

namespace App\Http\Requests\Oral;

use App\Oral\Application\AccessExam;
use Illuminate\Http\Request;
use stdClass;

final class AttemptAccess
{
    public function __construct(private AccessExam $access) {}

    public function resolve(Request $request, string $token, bool $verified = true): stdClass
    {
        try {
            return $this->access->resolve($token, now()->timestamp, $verified, fn ($id) => $request->session()->get('oral.'.$id, '')) ?? abort(404);
        } catch (\DomainException) {
            abort(403);
        }
    }
}
