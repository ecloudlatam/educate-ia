<?php

namespace App\Filament\Pages;

use App\Services\Practices;
use Filament\Pages\Page;

abstract class AcademicPage extends Page
{
    public static function canAccess(): bool
    {
        return Workspace::canAccess() && auth()->user()->can('exams.manage') && in_array(auth()->user()->role, ['representative', 'teacher'], true);
    }

    protected function library(): Practices
    {
        abort_unless(static::canAccess(), 403);

        return new Practices(auth()->user());
    }
}
