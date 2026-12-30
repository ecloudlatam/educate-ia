<?php

namespace App\Providers\Filament;

use App\Filament\Academic\ApiConsumptions;
use App\Filament\Pages\ActivateRepresentative;
use App\Filament\Pages\PortalLogin;
use App\Filament\Pages\Workspace;
use App\Filament\Resources\RoleResource;
use App\Filament\Widgets\ExamsTable;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

class PortalPanelsProvider extends ServiceProvider
{
    public function boot(): void
    {
        Livewire::component('activate-representative', ActivateRepresentative::class);
        Livewire::component('exams-table', ExamsTable::class);
    }

    public function register(): void
    {
        foreach (['superuser' => 'admin', 'representative' => 'representante', 'teacher' => 'docente'] as $role => $path) {
            Filament::registerPanel(fn (): Panel => $this->panel($role, $path));
        }
    }

    private function panel(string $role, string $path): Panel
    {
        $panel = Panel::make()
            ->id($role)
            ->path($path)
            ->login(PortalLogin::class)
            ->brandName('Educa IA')
            ->colors(['primary' => Color::Teal])
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.echo'))
            ->pages([Workspace::class])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);

        if ($role !== 'superuser') {
            $panel->navigationGroups([
                'Organización',
                'Evaluaciones',
                'Biblioteca',
                'Monitoreo',
            ]);
            $panel->discoverPages(in: app_path('Filament/Academic'), for: 'App\\Filament\\Academic');
            $panel->routes(fn () => Route::get('/activar/{user}/{token}', ActivateRepresentative::class)
                ->middleware('throttle:8,1,representative-activation')->name('invitation'));
        }

        if ($role === 'superuser') {
            $panel->default()
                ->navigationGroups(['Monitoreo'])
                ->pages([ApiConsumptions::class])
                ->resources([RoleResource::class])
                ->plugin(FilamentShieldPlugin::make());
        }

        return $panel;
    }
}
