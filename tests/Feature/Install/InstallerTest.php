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
})->with(['/install', '/install.sh', '/install/mac', '/install.ps1']);

it('keeps an existing identity when a token is supplied as well', function (string $path, string $enrol) {
    // Both installers tested the token first, and the agent refuses to replace
    // an identity it already has — so re-running with a token on a machine that
    // had already joined aborted the install. On Windows that abort landed
    // after the agent had been stopped, and because the WireGuard tunnel is its
    // own service the machine stayed reachable while never heartbeating again.
    $script = $this->get($path)->assertOk()->getContent();

    expect(strpos($script, 'state.json'))->toBeLessThan(strpos($script, $enrol));
})->with([
    'shell' => ['/install', '"$BIN" enroll'],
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
    $this->get('/install')->assertOk();

    expect($this->get('/install')->headers->get('Cache-Control'))->toContain('no-store');
});

it('serves the shell installer as a script rather than a download', function () {
    $this->get('/install')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/x-shellscript; charset=utf-8');
});

it('requires wireguard-go as well as wg before treating a Mac as ready', function () {
    // wg only configures a tunnel; on macOS wireguard-go is what carries it.
    // Checking for wg alone let a Mac with only wireguard-tools skip the
    // install and then fail to bring the tunnel up.
    $script = $this->get('/install')->assertOk()->getContent();

    expect($script)->toContain('command -v wg >/dev/null 2>&1 && command -v wireguard-go >/dev/null 2>&1')
        ->and($script)->toContain('/opt/homebrew/bin/brew')
        ->and($script)->toContain('"$brew" install wireguard-tools wireguard-go');
});

it('creates the binary directory before installing into it', function () {
    // A fresh Apple Silicon Mac has no /usr/local/bin, and BSD install then
    // fails with "/usr/local/bin/INS@XXXXXX: No such file or directory".
    $script = $this->get('/install')->assertOk()->getContent();

    expect(strpos($script, 'install -d -m 0755 "$(dirname "$BIN")"'))
        ->toBeLessThan(strpos($script, 'install -m 0755 "$tmp" "$BIN"'));
});

it('gives the macOS service a PATH that reaches Homebrew', function () {
    // launchd's default PATH is /usr/bin:/bin:/usr/sbin:/sbin, and the agent
    // runs wg and wireguard-go by name.
    $script = $this->get('/install')->assertOk()->getContent();

    expect($script)->toContain('<key>EnvironmentVariables</key>')
        ->and($script)->toContain('<string>/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin</string>');
});

it('serves the same shell installer at /install.sh, for hosts that allow it', function () {
    // Laravel Cloud refuses any `.sh` path at its nginx, so `/install` is the
    // published path — but commands already handed out name `/install.sh`.
    expect($this->get('/install.sh')->assertOk()->getContent())
        ->toBe($this->get('/install')->getContent());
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

/*
 * Stopping a scheduled task ends the instance that is running and does nothing
 * about the next trigger. This task has two that fire during an upgrade — a
 * repetition every five minutes, and a restart a minute after any failure,
 * which is what killing the agent looks like to the scheduler. Either one
 * brought the agent back while its own executable was being replaced, and the
 * install died on a file-already-exists error naming a path that had just been
 * freed.
 */
it('disables the Windows agent task before stopping it, so nothing restarts it mid-upgrade', function () {
    $script = $this->get('/install.ps1')->assertOk()->getContent();

    expect($script)->toContain('Disable-ScheduledTask');

    expect(strpos($script, 'Disable-ScheduledTask'))
        ->toBeLessThan(strpos($script, 'Stop-ScheduledTask'))
        ->toBeLessThan(strpos($script, 'Install-Binary -From'));
});

/*
 * A task left disabled would never fire its own triggers again: the agent
 * would run until the next reboot and then stay down for good, which is the
 * failure this installer works hardest to avoid.
 */
it('re-enables the Windows agent task on both the failing and the succeeding path', function () {
    $script = $this->get('/install.ps1')->assertOk()->getContent();

    // Once where the new task is registered, once where the old one is put
    // back after a failure.
    expect(substr_count($script, 'Enable-ScheduledTask'))->toBeGreaterThanOrEqual(2);

    $catch = substr($script, strpos($script, 'Install failed. Restarting'));

    expect($catch)->toContain('Enable-ScheduledTask')
        ->and($catch)->toContain('Start-ScheduledTask');
});

/*
 * Windows renames a file that is open, including one it is executing, but will
 * not overwrite or delete it. Moving the old binary aside therefore succeeds
 * whatever still holds it — and moving rather than deleting means a failure at
 * the next step can be undone, instead of leaving a machine with no agent.
 */
it('moves the old Windows binary aside rather than overwriting it in place', function () {
    $script = $this->get('/install.ps1')->assertOk()->getContent();

    expect($script)->toContain('function Install-Binary')
        ->and($script)->not->toContain('Move-Item -Path $Staged -Destination $Binary');

    $swap = substr($script, strpos($script, 'function Install-Binary'));
    $swap = substr($swap, 0, strpos($swap, "\n}"));

    // The old binary is put back if the new one cannot be moved into place.
    expect($swap)->toContain('$retired')
        ->and($swap)->toContain('Move-Item -Path $retired -Destination $To');
});

/*
|--------------------------------------------------------------------------
| The Mac setup script
|--------------------------------------------------------------------------
*/

it('runs the whole Mac setup only once it has been downloaded in full', function () {
    // zsh reads a piped script as it runs it. Wrapping everything in a function
    // called on the last line means a truncated download runs nothing, and a
    // command that reads stdin cannot swallow the rest of the script.
    $script = trim($this->get('/install/mac')->assertOk()->getContent());

    expect($script)
        ->toContain('main() {')
        ->toEndWith('main "$@"');
});

it('installs Homebrew without prompts and as the signed-in user', function () {
    $script = $this->get('/install/mac')->assertOk()->getContent();

    expect($script)
        ->toContain('NONINTERACTIVE=1')
        ->toContain('EUID != 0')
        ->toContain('sudo -v');
});

it('adds Homebrew to the PATH and then hands over to the agent installer', function () {
    config(['app.url' => 'https://control.example']);

    $script = $this->get('/install/mac')->assertOk()->getContent();

    expect(strpos($script, '.zprofile'))
        ->toBeGreaterThan(strpos($script, 'NONINTERACTIVE=1'))
        ->toBeLessThan(strpos($script, '"$server/install"'))
        ->and($script)->toContain('sudo sh -s -- "$@"');
});

it('follows GitHub API redirects itself when the repository has been renamed', function () {
    // After a rename the old name still finds the release, but the asset
    // request answers 301 with another api.github.com address. That address
    // serves JSON describing the file, and passing it on installed the JSON as
    // the agent. Only a redirect away from the API may reach the installer.
    configureReleases();

    Http::fake([
        'api.github.com/repos/owner/repo/releases/latest' => Http::response([
            'assets' => [['id' => 42, 'name' => 'hyperlocal-agent-linux-amd64']],
        ]),
        'api.github.com/repos/owner/repo/releases/assets/42' => Http::response(
            '', 301, ['Location' => 'https://api.github.com/repositories/7/releases/assets/42'],
        ),
        'api.github.com/repositories/7/releases/assets/42' => Http::response(
            '', 302, ['Location' => 'https://objects.example/signed/hyperlocal-agent'],
        ),
    ]);

    $this->get('/agent/download/linux-amd64')
        ->assertRedirect('https://objects.example/signed/hyperlocal-agent');
});

it('asks for the asset at the address the release reports', function () {
    configureReleases();

    Http::fake([
        'api.github.com/repos/owner/repo/releases/latest' => Http::response([
            'assets' => [[
                'id' => 42,
                'name' => 'hyperlocal-agent-linux-amd64',
                'url' => 'https://api.github.com/repos/owner/renamed/releases/assets/42',
            ]],
        ]),
        'api.github.com/repos/owner/renamed/releases/assets/42' => Http::response(
            '', 302, ['Location' => 'https://objects.example/signed/hyperlocal-agent'],
        ),
    ]);

    $this->get('/agent/download/linux-amd64')
        ->assertRedirect('https://objects.example/signed/hyperlocal-agent');
});

it('refuses an API redirect loop rather than handing it to the installer', function () {
    configureReleases();

    Http::fake([
        'api.github.com/repos/owner/repo/releases/latest' => Http::response([
            'assets' => [['id' => 42, 'name' => 'hyperlocal-agent-linux-amd64']],
        ]),
        'api.github.com/*' => Http::response(
            '', 301, ['Location' => 'https://api.github.com/repos/owner/repo/releases/assets/42'],
        ),
    ]);

    $this->get('/agent/download/linux-amd64')->assertStatus(424);
});

it('checks that the download is a program before installing it', function () {
    $script = $this->get('/install')->assertOk()->getContent();

    expect($script)->toContain('7f454c46|cffaedfe|cefaedfe|cafebabe')
        ->and(strpos($script, '7f454c46'))->toBeLessThan(strpos($script, 'install -m 0755 "$tmp" "$BIN"'));
});

it('still installs WireGuard when apt-get update fails', function () {
    $script = $this->get('/install')->assertOk()->getContent();

    expect($script)->not->toContain('apt-get update -qq && apt-get install')
        ->toContain('apt-get update -qq || warn');
});

it('keeps the listen port of an existing install when none is given', function () {
    // A second server behind the same router runs on its own forwarded port.
    // An upgrade that reset it to the default cut it off from everything
    // outside the building, with nothing on the server reporting a fault.
    $script = $this->get('/install')->assertOk()->getContent();

    expect($script)
        ->toContain('LISTEN_PORT="${LISTEN_PORT:-}"')
        ->toContain('/etc/systemd/system/hyperlocal-agent.service \\')
        ->toContain('/Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist 2>/dev/null')
        ->and(strpos($script, 'LISTEN_PORT="${LISTEN_PORT:-51827}"'))
        ->toBeLessThan(strpos($script, '--listen-port $LISTEN_PORT'));
});
