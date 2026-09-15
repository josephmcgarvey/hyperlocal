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

it('keeps an existing identity when a token is supplied as well', function (string $path, string $enrol) {
    // Both installers tested the token first, and the agent refuses to replace
    // an identity it already has — so re-running with a token on a machine that
    // had already joined aborted the install. On Windows that abort landed
    // after the agent had been stopped, and because the WireGuard tunnel is its
    // own service the machine stayed reachable while never heartbeating again.
    $script = $this->get($path)->assertOk()->getContent();

    expect(strpos($script, 'state.json'))->toBeLessThan(strpos($script, $enrol));
})->with([
    'shell' => ['/install.sh', '"$BIN" enroll'],
    'powershell' => ['/install.ps1', '$Staged enroll'],
]);

it('does not stop the Windows agent until everything that can fail has run', function () {
    // The stop is the point of no return: the tunnel outlives the agent, so a
    // failure after it produces a device that looks online and reports nothing.
    // Downloading and enrolling therefore happen first, from a staged binary,
    // while the old agent is still running.
    $script = $this->get('/install.ps1')->assertOk()->getContent();

    expect(strpos($script, 'Stop-ScheduledTask'))
        ->toBeGreaterThan(strpos($script, 'Invoke-WebRequest'))
        ->toBeGreaterThan(strpos($script, '$Staged enroll'));
});

it('registers a Windows agent task that survives a laptop running on battery', function () {
    // The task was built with the ScheduledTasks cmdlets, which fill anything
    // unspecified with Task Scheduler's defaults: no start on battery, and stop
    // when the charger is unplugged. An agent killed that way never came back —
    // the boot trigger does not refire — while the WireGuard tunnel service kept
    // its last configuration, so a laptop worked at home and timed out away.
    $script = $this->get('/install.ps1')->assertOk()->getContent();

    expect($script)->not->toContain('New-ScheduledTaskSettingsSet');

    preg_match('/@"\r?\n(.*?)\r?\n"@/s', $script, $match);
    expect($match)->not->toBeEmpty();

    // PowerShell expands these when the here-string is evaluated.
    $xml = preg_replace('/\$[A-Za-z]+/', 'placeholder', $match[1]);

    $document = new DOMDocument;
    expect($document->loadXML($xml))->toBeTrue();

    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('t', 'http://schemas.microsoft.com/windows/2004/02/mit/task');
    $value = fn (string $path) => $xpath->evaluate("string($path)");

    expect($value('//t:Settings/t:DisallowStartIfOnBatteries'))->toBe('false')
        ->and($value('//t:Settings/t:StopIfGoingOnBatteries'))->toBe('false')
        ->and($value('//t:Settings/t:MultipleInstancesPolicy'))->toBe('IgnoreNew')
        ->and($value('//t:Settings/t:ExecutionTimeLimit'))->toBe('PT0S')
        ->and($value('//t:Principal/t:UserId'))->toBe('S-1-5-18')
        ->and($xpath->query('//t:BootTrigger')->length)->toBe(1)
        // The safety net: a repetition with no Duration repeats indefinitely,
        // and IgnoreNew makes it a no-op while the agent is already running.
        ->and($value('//t:TimeTrigger/t:Repetition/t:Interval'))->toBe('PT5M')
        ->and($xpath->query('//t:TimeTrigger/t:Repetition/t:Duration')->length)->toBe(0);
});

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

it('never sends the release token to the device', function () {
    configureReleases();
    fakeRelease();

    $response = $this->get('/agent/download/linux-amd64');

    expect($response->headers->get('Location'))->not->toContain('ghp_secret')
        ->and($response->getContent())->not->toContain('ghp_secret');
});

it('serves the binary without a token, because a joining machine has none', function () {
    // This was gated on an enrollment token at first, which is incompatible
    // with joining by device code: the agent is downloaded before the machine
    // has anything. The binary carries no credentials, so the gate protected
    // nothing and prevented the token-free join.
    configureReleases();
    fakeRelease();

    $this->get('/agent/download/linux-amd64')
        ->assertRedirect('https://objects.example/signed/hyperlocal-agent');
});

it('still accepts a token, so the enrollment path is unchanged', function () {
    configureReleases();
    fakeRelease();

    $this->get('/agent/download/linux-amd64?token='.usableToken())->assertRedirect();
});

it('does not consume a use when a token is supplied', function () {
    configureReleases();
    fakeRelease();

    $plaintext = EnrollmentToken::generatePlaintext();
    $token = EnrollmentToken::factory()->withPlaintext($plaintext)->create(['uses' => 0]);

    $this->get('/agent/download/linux-amd64?token='.$plaintext)->assertRedirect();

    expect($token->fresh()->uses)->toBe(0);
});

it('rejects a platform that is not a published build', function (string $platform) {
    configureReleases();

    $this->get('/agent/download/'.$platform)->assertNotFound();
})->with([
    'invented' => 'linux-riscv',
    'plausible but wrong' => 'linux-x86_64',
]);

it('reports an upstream failure as 4xx, so the edge does not eat the message', function () {
    // Laravel Cloud's proxy replaces the body of a 5xx from the origin with its
    // own plain-text page. A 502 here meant the operator saw "error code: 502"
    // and nothing else, which is how a wrong repository name went undiagnosed.
    configureReleases();

    Http::fake(['api.github.com/*' => Http::response(['message' => 'nope'], 404)]);

    $response = $this->getJson('/agent/download/linux-amd64');

    expect($response->status())->toBeLessThan(500)
        ->and($response->json('message'))->toContain('Could not read the agent release');
});

it('says so plainly when releases are not configured', function () {
    $this->get('/agent/download/linux-amd64')->assertStatus(424);
});

it('asks GitHub for the windows build by its .exe name', function () {
    configureReleases();
    fakeRelease('hyperlocal-agent-windows-amd64.exe');

    $this->get('/agent/download/windows-amd64?token='.usableToken())->assertRedirect();
});

/*
|--------------------------------------------------------------------------
| Saying what went wrong
|--------------------------------------------------------------------------
|
| These all arrived as the same bare 502 at first, which left an operator with
| a broken install and no way to tell a wrong repository from an expired token.
|
*/

it('names the cause when the release cannot be read', function (int $githubStatus, string $expected) {
    configureReleases();

    Http::fake([
        'api.github.com/*' => Http::response(['message' => 'nope'], $githubStatus),
    ]);

    $response = $this->getJson('/agent/download/linux-amd64')->assertStatus(424);

    expect($response->json('message'))->toContain($expected);
})->with([
    'expired token' => [401, 'token was rejected'],
    'insufficient scope' => [403, 'lacks permission'],
    'wrong repository' => [404, 'check the name'],
]);

it('never puts the release token in an error a device can read', function () {
    // Asserted with debug off, which is the only configuration this endpoint is
    // meant to run in. With APP_DEBUG on, Laravel's stack trace renders the
    // arguments passed to Http::withToken and the token appears in the page —
    // one more reason the deployment guide insists on disabling it.
    config(['app.debug' => false]);

    configureReleases();

    Http::fake(['api.github.com/*' => Http::response(['message' => 'nope'], 401)]);

    $response = $this->getJson('/agent/download/linux-amd64');

    expect($response->getContent())->not->toContain('ghp_secret');
});

it('lists what the release does publish when the build is missing', function () {
    configureReleases();
    fakeRelease('hyperlocal-agent-darwin-arm64');

    $response = $this->getJson('/agent/download/linux-amd64')->assertNotFound();

    expect($response->json('message'))->toContain('hyperlocal-agent-darwin-arm64');
});

/*
|--------------------------------------------------------------------------
| The relay build
|--------------------------------------------------------------------------
|
| Served the same way as the agent, so a server that needs a relay does not
| also need a credential for the repository it comes from.
|
*/

it('serves the relay build', function () {
    configureReleases();
    fakeRelease('hyperlocal-relay-linux-amd64');

    $this->get('/relay/download/linux-amd64')
        ->assertRedirect('https://objects.example/signed/hyperlocal-agent');
});

it('offers no relay build for a platform it is not published for', function (string $platform) {
    // The relay wants a public address and a stable host, which is not a
    // description of a laptop, so it is built for Linux only.
    configureReleases();

    $this->get('/relay/download/'.$platform)->assertNotFound();
})->with(['darwin-arm64', 'windows-amd64']);

it('keeps the two components apart', function () {
    configureReleases();

    // Only the agent asset is published here, so asking for a relay must not
    // quietly hand back an agent.
    fakeRelease('hyperlocal-agent-linux-amd64');

    $response = $this->getJson('/relay/download/linux-amd64')->assertNotFound();

    expect($response->json('message'))->toContain('hyperlocal-relay-linux-amd64');
});
