<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('educa:results')->everyMinute()->withoutOverlapping(10);
Schedule::command('educa:documents')->everyMinute()->withoutOverlapping(10);
