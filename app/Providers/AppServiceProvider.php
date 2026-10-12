<?php

namespace App\Providers;

use App\Listeners\RecordAuthenticationEvents;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceEndpoint;
use App\Models\DeviceKey;
use App\Models\DevicePeerMapAck;
use App\Models\EnrollmentToken;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\Network;
use App\Models\PeerMapRevision;
use App\Models\SystemSetting;
use App\Models\Tag;
use App\Models\TmuxSession;
use App\Models\User;
use App\Services\Agents\AgentFleet;
use App\Services\Agents\LatestAgentRelease;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped rather than singleton: both memoise a lookup that goes to the
        // database and, for the release, across the network, and both should
        // forget it between requests rather than for the life of the process.
        $this->app->scoped(LatestAgentRelease::class);
        $this->app->scoped(AgentFleet::class);
    }

    public function boot(): void
    {
        $this->registerMorphMap();
        $this->registerRateLimiters();

        Event::listen(Login::class, [RecordAuthenticationEvents::class, 'handleLogin']);
        Event::listen(Logout::class, [RecordAuthenticationEvents::class, 'handleLogout']);
        Event::listen(Failed::class, [RecordAuthenticationEvents::class, 'handleFailed']);
    }

    /**
     * Morph keys are stored in the audit trail and in Sanctum's tokenable
     * columns, so they are pinned to stable aliases rather than class names.
     *
     * The map is enforced, which means every model that can appear as an audit
     * subject or group member must be listed — an omission fails loudly rather
     * than writing a class name into a column that expects an alias.
     */
    private function registerMorphMap(): void
    {
        Relation::enforceMorphMap([
            'acl_rule' => AclRule::class,
            'device' => Device::class,
            'device_endpoint' => DeviceEndpoint::class,
            'device_key' => DeviceKey::class,
            'device_peer_map_ack' => DevicePeerMapAck::class,
            'enrollment_token' => EnrollmentToken::class,
            'group' => Group::class,
            'group_membership' => GroupMembership::class,
            'network' => Network::class,
            'peer_map_revision' => PeerMapRevision::class,
            'system_setting' => SystemSetting::class,
            'tag' => Tag::class,
            'tmux_session' => TmuxSession::class,
            'user' => User::class,
        ]);
    }

    /**
     * BUILD_PLAN.md requires limits on authentication, enrollment, heartbeat and
     * key operations.
     */
    private function registerRateLimiters(): void
    {
        // Enrollment is unauthenticated and consumes one-use tokens, so it is
        // limited tightly and keyed by source address.
        RateLimiter::for('enrollment', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perHour(60)->by($request->ip()),
        ]);

        // An agent waiting for approval polls every few seconds by design, so
        // this is far looser than enrollment — but still per address, so it
        // cannot become a way to grind user codes.
        RateLimiter::for('activation-poll', fn (Request $request) => [
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // The installer is unauthenticated and each download costs an outbound
        // call to GitHub. Generous enough to reinstall a fleet, tight enough
        // that the endpoint is not a free proxy.
        RateLimiter::for('installer', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip()),
            Limit::perHour(120)->by($request->ip()),
        ]);

        // A relay reports once a minute. The allowance is generous enough for a
        // few relays and a restart loop, and tight enough that an unsigned
        // flood costs an attacker more than it costs us — every rejected report
        // still has to have its signature computed.
        RateLimiter::for('relay-report', fn (Request $request) => [
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // Authenticated agents poll frequently; the limit is per device so one
        // misbehaving agent cannot starve the others.
        RateLimiter::for('agent', function (Request $request) {
            $device = $request->user();

            return $device === null
                ? Limit::perMinute(30)->by($request->ip())
                : Limit::perMinute(120)->by('device:'.$device->getKey());
        });
    }
}
