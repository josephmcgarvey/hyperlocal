<?php

namespace App\Actions\Enrollment;

use App\Enums\AuditAction;
use App\Enums\DeviceKeyType;
use App\Enums\DeviceStatus;
use App\Exceptions\EnrollmentRejected;
use App\Models\Device;
use App\Models\DeviceKey;
use App\Models\EnrollmentToken;
use App\Models\Tag;
use App\Services\Audit\AuditRecorder;
use App\Services\Networking\AddressAllocator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a one-use enrollment token into an enrolled device with an address and
 * its own API credential.
 *
 * The whole claim runs in one transaction so that a failure anywhere — an
 * exhausted pool, a duplicate public key — leaves the token unused and the
 * address unallocated.
 */
class ClaimEnrollment
{
    public function __construct(
        private readonly AddressAllocator $allocator,
        private readonly AuditRecorder $audit,
    ) {}

    /**
     * @param  array{hostname: string, public_key: string, os?: ?string, os_version?: ?string, arch?: ?string, agent_version?: ?string, ssh_user?: ?string, display_name?: ?string}  $attributes
     *
     * @throws EnrollmentRejected
     */
    public function handle(string $plaintextToken, array $attributes): EnrollmentResult
    {
        try {
            return $this->claim($plaintextToken, $attributes);
        } catch (EnrollmentRejected $rejection) {
            // Recorded out here on purpose. Writing it inside the transaction
            // would roll the audit row back along with the rejected claim,
            // leaving failed attempts — the ones worth watching — invisible.
            $this->audit->record(
                AuditAction::EnrollmentClaimRejected,
                $rejection->tokenId === null
                    ? null
                    : EnrollmentToken::find($rejection->tokenId),
                context: ['reason' => $rejection->reason],
            );

            throw $rejection;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws EnrollmentRejected
     */
    private function claim(string $plaintextToken, array $attributes): EnrollmentResult
    {
        return DB::transaction(function () use ($plaintextToken, $attributes): EnrollmentResult {
            $token = $this->lockToken($plaintextToken);

            $network = $token->network()->lockForUpdate()->firstOrFail();

            $addresses = $this->allocator->allocate($network);

            $device = Device::create([
                'network_id' => $network->getKey(),
                'hostname' => $attributes['hostname'],
                // Defaulted to the hostname so every device arrives with a
                // name, which the operator can then change. A blank display
                // name used to leave the panel showing the hostname by
                // fallback, so renaming a device looked like it had no name
                // rather than like it had its own.
                'display_name' => ($attributes['display_name'] ?? null) ?: $attributes['hostname'],
                'os' => $attributes['os'] ?? null,
                'os_version' => $attributes['os_version'] ?? null,
                'arch' => $attributes['arch'] ?? null,
                'agent_version' => $attributes['agent_version'] ?? null,
                'ssh_user' => $attributes['ssh_user'] ?? null,
                'status' => $network->auto_approve_devices
                    ? DeviceStatus::Active
                    : DeviceStatus::Pending,
                ...$addresses->toAttributes(),
            ]);

            $device->forceFill([
                'enrolled_at' => Carbon::now(),
                'approved_at' => $network->auto_approve_devices ? Carbon::now() : null,
            ])->save();

            // The agent generated this key pair locally and sent only the public
            // half. The server has no way to reconstruct the private key.
            DeviceKey::create([
                'device_id' => $device->getKey(),
                'type' => DeviceKeyType::WireGuard,
                'public_key' => $attributes['public_key'],
                'expires_at' => Carbon::now()->addDays($network->credentialLifetimeDays()),
            ]);

            $this->applyTokenTags($token, $device);

            $token->registerUse();

            $expiresAt = Carbon::now()->addDays($network->credentialLifetimeDays());
            $credential = $device->createToken('agent', ['device:agent'], $expiresAt);

            $this->audit->record(AuditAction::EnrollmentTokenUsed, $token, [
                'after' => [
                    'uses' => $token->uses,
                    'consumed_at' => $token->consumed_at?->toIso8601String(),
                    'device_id' => $device->getKey(),
                ],
            ], actor: $device);

            $this->audit->record(AuditAction::DeviceEnrolled, $device, [
                'after' => [
                    'hostname' => $device->hostname,
                    'ipv4_address' => $device->ipv4_address,
                    'ipv6_address' => $device->ipv6_address,
                    'status' => $device->status->value,
                ],
            ], actor: $device);

            return new EnrollmentResult(
                device: $device->fresh(),
                bearerToken: $credential->plainTextToken,
                bearerTokenExpiresAt: $expiresAt->toIso8601String(),
            );
        });
    }

    /**
     * Find and lock the token, rejecting anything unusable.
     *
     * The row lock is what makes a one-use token genuinely one-use under
     * concurrent claims: the second claimant blocks here until the first has
     * committed its `uses` increment, then sees the token as consumed.
     *
     * @throws EnrollmentRejected
     */
    private function lockToken(string $plaintextToken): EnrollmentToken
    {
        $token = EnrollmentToken::query()
            ->where('token_hash', EnrollmentToken::hashPlaintext($plaintextToken))
            ->lockForUpdate()
            ->first();

        if ($token === null) {
            throw new EnrollmentRejected('unknown_token');
        }

        if (! $token->isUsable()) {
            throw new EnrollmentRejected(
                $token->rejectionReason() ?? 'unusable',
                $token->getKey(),
            );
        }

        return $token;
    }

    /**
     * Apply the tags the operator scoped the token to. These drive ACL policy,
     * so they come from the token rather than from anything the agent claims.
     */
    private function applyTokenTags(EnrollmentToken $token, Device $device): void
    {
        $slugs = array_filter((array) ($token->tags ?? []));

        if ($slugs === []) {
            return;
        }

        $tagIds = collect($slugs)->map(function (string $slug) use ($token): string {
            $slug = Str::slug($slug);

            return Tag::firstOrCreate(
                ['network_id' => $token->network_id, 'slug' => $slug],
                ['name' => Str::title(str_replace('-', ' ', $slug))],
            )->getKey();
        })->all();

        $device->tags()->sync($tagIds);
    }
}
