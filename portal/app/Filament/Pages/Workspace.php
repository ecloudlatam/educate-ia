<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;

class Workspace extends Page
{
    protected static string $view = 'filament.workspace';

    public static function getRoutePath(): string
    {
        return '/';
    }

    protected static ?string $navigationIcon = 'heroicon-o-home';

    public static function getNavigationLabel(): string
    {
        return match (Filament::getCurrentPanel()?->getId()) {
            'superuser' => 'Instituciones',
            'representative' => 'Docentes',
            default => 'Evaluaciones',
        };
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        $panel = Filament::getCurrentPanel();

        return $panel && (Filament::auth()->user()?->canAccessPanel($panel) ?? false);
    }

    protected function getViewData(): array
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        if ($user->role === 'superuser') {
            return [
                'content' => 'administration',
                'institutions' => DB::table('institutions')
                    ->leftJoin('users', function ($join) {
                        $join->on('users.institution_id', '=', 'institutions.id')->where('users.role', 'representative');
                    })
                    ->orderBy('institutions.name')
                    ->get(['institutions.name', 'users.name as representative', 'users.email', 'users.id as representative_id', 'users.pending_activation']),
            ];
        }

        $tenant = $user->institution_id;
        $institution = DB::table('institutions')->find($tenant);
        if ($user->role === 'representative') {
            return [
                'content' => 'representative',
                'institution' => $institution,
                'teachers' => User::query()->where('institution_id', $tenant)
                    ->where('role', 'teacher')->orderBy('name')->get(['name', 'email']),
            ];
        }

        return [
            'content' => 'dashboard',
            'institution' => $institution,
            'students' => DB::table('students')->where('institution_id', $tenant)->orderBy('name')->get(),
            'exams' => DB::table('exams')->where('institution_id', $tenant)
                ->where('user_id', $user->id)->latest('id')->get(),
            'attempts' => DB::table('attempts')->join('exams', 'attempts.exam_id', '=', 'exams.id')
                ->join('students', 'attempts.student_id', '=', 'students.id')
                ->where('exams.institution_id', $tenant)->where('exams.user_id', $user->id)
                ->latest('attempts.id')->get(['attempts.*', 'exams.title', 'students.name']),
        ];
    }
}
