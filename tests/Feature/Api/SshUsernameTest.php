<?php

use App\Models\Device;
use App\Models\EnrollmentToken;
use App\Models\Network;
use App\Rules\SshUsername;
use Illuminate\Support\Facades\Validator;

/**
 * Declared here rather than reused from EnrollmentClaimTest: a helper defined
 * in another test file is only available once that file has been loaded, which
 * makes it depend on suite ordering.
 */
function sshUsernameClaim(array $overrides = []): array
{
    $plaintext = EnrollmentToken::generatePlaintext();
    $network = Network::factory()->withPool('100.100.0.0/24')->create();
    EnrollmentToken::factory()->withPlaintext($plaintext)->create(['network_id' => $network->id]);

    return array_merge([
        'token' => $plaintext,
        'hostname' => 'workstation',
        'public_key' => wireGuardPublicKey(),
        'os' => 'linux',
        'arch' => 'amd64',
        'ssh_user' => 'dev',
    ], $overrides);
}

/*
|--------------------------------------------------------------------------
| What the rule accepts
|--------------------------------------------------------------------------
|
| POSIX.1 permits uppercase and dots in a user name. Rejecting them broke
| enrollment from Windows, where accounts are conventionally capitalised, and
| from directory-joined machines using first.last.
|
*/

it('accepts a username POSIX allows', function (string $username) {
    $result = Validator::make(['u' => $username], ['u' => new SshUsername]);

    expect($result->passes())->toBeTrue("rejected {$username}");
})->with(['dev', 'root', 'Joe', 'JMcGarvey', 'joe.mcgarvey', 'joe_m', 'joe-m', 'user123', '_svc']);

/*
|--------------------------------------------------------------------------
| What it refuses, and why
|--------------------------------------------------------------------------
|
| The value is interpolated into the SSH and tmux commands the panel offers
| for copying, which a person pastes into a shell. Anything with shell meaning
| would run when they did.
|
*/

it('refuses a username that would not survive being pasted into a shell', function (string $username) {
    $result = Validator::make(['u' => $username], ['u' => new SshUsername]);

    expect($result->passes())->toBeFalse("accepted {$username}");
})->with([
    'space' => 'joe mcgarvey',
    'semicolon' => 'joe;rm -rf ~',
    'backtick' => 'joe`id`',
    'dollar' => 'joe$USER',
    'command substitution' => 'joe$(id)',
    'pipe' => 'joe|id',
    'ampersand' => 'joe&',
    'quote' => "joe'",
    'newline' => "joe\nid",
    'at sign' => 'joe@host',
    'leading hyphen' => '-oProxyCommand=id',
    'leading dot' => '.joe',
]);

it('leaves an absent username alone, which falls back to root', function () {
    // ssh_user is nullable, and a non-implicit rule skips an empty value. That
    // is the intended behaviour: Device::sshCommand uses root when it is unset.
    $result = Validator::make(['u' => ''], ['u' => ['nullable', new SshUsername]]);

    expect($result->passes())->toBeTrue()
        ->and(Device::factory()->make(['ssh_user' => null])->sshCommand())->toContain('root@');
});

it('keeps a leading hyphen out, so ssh cannot read the user as a flag', function () {
    // ssh -oProxyCommand=... @host executes the command. The destination has to
    // start with something ssh cannot mistake for an option.
    $result = Validator::make(['u' => '-oProxyCommand=id'], ['u' => new SshUsername]);

    expect($result->passes())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Both entry points
|--------------------------------------------------------------------------
*/

it('applies the same rule at enrollment as in the panel', function () {
    $this->postJson('/api/v1/enrollments/claim', sshUsernameClaim([
        'ssh_user' => 'Joe',
    ]))->assertCreated();

    expect(Device::latest()->first()->ssh_user)->toBe('Joe');
});

it('still refuses a shell-bearing username at enrollment', function () {
    $this->postJson('/api/v1/enrollments/claim', sshUsernameClaim([
        'ssh_user' => 'joe;id',
    ]))->assertStatus(422)->assertJsonValidationErrors('ssh_user');
});
