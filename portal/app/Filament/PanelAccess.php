<?php

namespace App\Filament;

use Filament\Facades\Filament;

final class PanelAccess
{
    public static function canAccess(): bool
    {
        $panel = Filament::getCurrentPanel();

        return $panel && (Filament::auth()->user()?->canAccessPanel($panel) ?? false);
    }
}
