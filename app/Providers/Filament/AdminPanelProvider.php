<?php

namespace App\Providers\Filament;

use App\Filament\Widgets\HyperlocalOverview;
use App\Filament\Widgets\RecentAuditEvents;
use App\Filament\Widgets\RelayStatus;
use App\Filament\Widgets\StaleDevices;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Js;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Scripts the panel loads in the browser.
     *
     * Guarded on the manifest because Vite::asset() throws when it is absent,
     * and a panel provider is registered on every artisan command — including
     * the package:discover that composer install runs before the assets have
     * been built. Resolving eagerly therefore broke deployment at its first
     * step, on a machine where the manifest legitimately did not exist yet.
     *
     * Nothing renders in that window, so registering nothing is correct rather
     * than merely convenient. A manifest that exists but lacks the entry is a
     * broken build and is left to throw.
     *
     * The manifest path is a parameter so the absent case can be tested
     * without moving the real one out from under the rest of the suite.
     *
     * @return array<int, Js>
     */
    public function browserAssets(?string $manifest = null): array
    {
        if (! file_exists($manifest ?? public_path('build/manifest.json'))) {
            return [];
        }

        return [
            Js::make('hyperlocal-wireguard', Vite::asset('resources/js/wireguard.js')),
        ];
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Mounted at the root: there is no public site to share the
            // domain with, and putting the only interface behind /admin gave
            // the impression something else lived in front of it.
            ->path('')
            ->font('Nunito')

            // The export page generates a key pair and renders a QR code in the
            // browser, so that the private key never reaches the server.
            ->assets($this->browserAssets())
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
                'primary' => Color::Teal,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                HyperlocalOverview::class,
                RelayStatus::class,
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
