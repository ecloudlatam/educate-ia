<?php

namespace App\Teaching\Application;

enum RehearsalDenied
{
    case Missing;
    case Ended;
    case VoiceUnavailable;
}
