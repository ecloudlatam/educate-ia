<?php

namespace App\Practice\Application;

enum EntryDenied
{
    case Suspended;
    case OutsideGroup;
    case InvalidIdentity;
    case Unavailable;
}
