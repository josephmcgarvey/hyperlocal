<?php

use App\Providers\Filament\AdminPanelProvider;
use Filament\Facades\Filament;

it('registers no browser asset when the build has not run', function () {
    // A panel provider is registered on every artisan command, including the
    // package:discover that composer install runs before npm run build. Vite
    // throws on a missing manifest, so resolving eagerly broke deployment at
    // its first step — on a machine where the manifest legitimately did not
    // exist yet.
    $provider = new AdminPanelProvider(app());

    expect($provider->browserAssets('/nonexistent/manifest.json'))->toBe([]);
});

it('registers the export script once the build has run', function () {
    $provider = new AdminPanelProvider(app());

    expect($provider->browserAssets())->toHaveCount(1);
})->skip(
    fn () => ! file_exists(public_path('build/manifest.json')),
    'assets are not built in this environment'
);

it('boots the panel regardless', function () {
    expect(Filament::getPanel('admin')->getId())->toBe('admin');
});
