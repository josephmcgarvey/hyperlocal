<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\RecentAuditEvents;
use App\Filament\Widgets\StaleDevices;
use App\Filament\Widgets\TailnetOverview;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')

            // The product is called Hyperlocal wherever a person sees it. The
            // repository, binaries and service names are still tailnet-*, and
            // deliberately so — renaming those touches the Go module path, the
            // firewall table, the database and every deployed unit file.
            //
            // Stated here rather than left to APP_NAME so the interface keeps
            // its name even if that environment variable is changed. The logo
            // replaces this visually, but it is still the accessible name, the
            // page title and the logo's alt text.
            ->brandName('Hyperlocal')

            // Returned as a view, not a path. Filament inlines a brand logo
            // that implements Htmlable and wraps a string in <img>; only the
            // inlined form lets the artwork's fill="currentColor" resolve
            // against the panel's text colour, so one file covers both themes
            // and there is no dark-mode variant to keep in step.
            ->brandLogo(fn () => view('filament.brand-logo'))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))

            ->login()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                TailnetOverview::class,
                StaleDevices::class,
                RecentAuditEvents::class,
            ])
            ->navigationGroups([
                'Network',
                'Policy',
                'Administration',
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
