<?php

namespace App\Library\Application;

enum DeletionResult
{
    case Deleted;
    case LinkedPlans;
    case Unavailable;
}
