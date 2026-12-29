<?php

namespace App\Oral\Application;

enum IdentityResult
{
    case Verified;
    case MissingReference;
    case Rejected;
    case Conflict;
}
