<?php

use App\Models\EnrollmentToken;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;

function configureReleases(): void
{
    SystemSetting::write('agent.github_repo', 'owner/repo');
    SystemSetting::write('agent.github_token', 'ghp_secret', encrypted: true);
}

function fakeRelease(string $assetName = 'hyperlocal-agent-linux-amd64'): void
{
    Http::fake([
        'api.github.com/repos/owner/repo/releases/latest' => Http::response([
            'assets' => [['id' => 42, 'name' => $assetName]],
        ]),
        'api.github.com/repos/owner/repo/releases/assets/42' => Http::response(
            '', 302, ['Location' => 'https://objects.example/signed/hyperlocal-agent'],
        ),
    ]);
}

function usableToken(array $attributes = []): string
{
    $plaintext = EnrollmentToken::generatePlaintext();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create($attributes);

    return $plaintext;
}

/*
|--------------------------------------------------------------------------
| The scripts
|--------------------------------------------------------------------------
*/

it('serves an install script with this control plane baked in', function (string $path) {
    config(['app.url' => 'https://control.example']);

    $response = $this->get($path)->assertOk();

    expect($response->getContent())
        ->toContain('https://control.example')
        ->not->toContain('__SERVER_URL__');
})->with(['/install.sh', '/install.ps1']);

it('does not let an installer be cached, since it carries the host URL', function () {
    $this->get('/install.sh')->assertOk();

    expect($this->get('/install.sh')->headers->get('Cache-Control'))->toContain('no-store');
});

it('serves the shell installer as a script rather than a download', function () {
    $this->get('/install.sh')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/x-shellscript; charset=utf-8');
});

/*
|--------------------------------------------------------------------------
| The download
|--------------------------------------------------------------------------
*/

it('redirects a usable token to the signed asset URL', function () {
    configureReleases();
    fakeRelease();

    $this->get('/agent/download/linux-amd64?token='.usableToken())
        ->assertRedirect('https://objects.example/signed/hyperlocal-agent');
});

it('never sends the release token to the device', function () {
    configureReleases();
    fakeRelease();

    $response = $this->get('/agent/download/linux-amd64?token='.usableToken());

    expect($response->headers->get('Location'))->not->toContain('ghp_secret')
        ->and($response->getContent())->not->toContain('ghp_secret');
});

it('refuses a download without a usable token', function (?string $token) {
    configureReleases();
    fakeRelease();

    $this->get('/agent/download/linux-amd64'.($token === null ? '' : '?token='.$token))
        ->assertUnauthorized();
})->with([
    'none' => null,
    'unknown' => 'hl_neverissued',
]);

it('refuses a revoked token, so revoking also stops new installs', function () {
    configureReleases();
    fakeRelease();

    $this->get('/agent/download/linux-amd64?token='.usableToken(['revoked_at' => now()]))
        ->assertUnauthorized();
});

it('does not consume a use, because downloading is not enrolling', function () {
    configureReleases();
    fakeRelease();

    $plaintext = EnrollmentToken::generatePlaintext();
    $token = EnrollmentToken::factory()->withPlaintext($plaintext)->create(['uses' => 0]);

    $this->get('/agent/download/linux-amd64?token='.$plaintext)->assertRedirect();

    expect($token->fresh()->uses)->toBe(0)
        ->and($token->fresh()->isUsable())->toBeTrue();
});

it('rejects a platform that is not a published build', function (string $platform) {
    configureReleases();

    $this->get('/agent/download/'.$platform.'?token='.usableToken())->assertNotFound();
})->with([
    'invented' => 'linux-riscv',
    'plausible but wrong' => 'linux-x86_64',
]);

it('says so plainly when releases are not configured', function () {
    $this->get('/agent/download/linux-amd64?token='.usableToken())->assertStatus(503);
});

it('asks GitHub for the windows build by its .exe name', function () {
    configureReleases();
    fakeRelease('hyperlocal-agent-windows-amd64.exe');

    $this->get('/agent/download/windows-amd64?token='.usableToken())->assertRedirect();
});
