<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('educa:results')->everyMinute()->withoutOverlapping(10);
Schedule::command('educa:documents')->everyMinute()->withoutOverlapping(10);

if (filled(config('exam.question_bus_url'))) {
    Schedule::command('educa:question-bus')->everyFiveSeconds()->withoutOverlapping(2);
}

if (filled(config('exam.question_bus_url'))) {
    Schedule::call(fn () => app(\App\Study\Infrastructure\RelayStudyMessages::class)->execute())
        ->name('educa:study-bus')->everyFiveSeconds()->withoutOverlapping(2);
}
