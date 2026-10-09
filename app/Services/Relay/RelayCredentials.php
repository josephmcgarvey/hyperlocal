<?php

namespace App\Services\Relay;

use App\Models\Device;
use App\Models\Network;
use App\Models\SystemSetting;

/**
 * Issues the credential a device presents to the relay.
 *
 * Each device receives an HMAC of its own public key under the relay's shared
 * secret, and never the secret itself. That distinction is the whole security
 * of the scheme: a device holding the shared secret could mint a token for any
 * key and hijack another device's relay session, black-holing its traffic. A
 * device holding only its own token can register as nobody but itself.
 *
 * Tokens are derived on demand and never persisted — the shared secret already
 * in settings is the only thing worth protecting.
 */
class RelayCredentials
{
    public const ADDRESS_KEY = 'relay.endpoint';

    public const SECRET_KEY = 'relay.shared_secret';

    /**
     * The relay a network's devices should use, or null when none is available.
     */
    public function addressFor(Network $network): ?string
    {
        if (! $this->enabledFor($network)) {
            return null;
        }

        return $this->overrideFor($network) ?? $this->systemAddress();
    }

    /**
     * This network's own relay address, or null when it has none.
     *
     * A blank field means "no override", not "no relay". Saving the form stores
     * an empty string rather than removing the key, so `??` alone treated a
     * cleared field as a deliberate empty address and switched relaying off —
     * the opposite of what the field's own help text promises.
     */
    public function overrideFor(Network $network): ?string
    {
        $address = $network->relay_settings['address'] ?? null;

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    /**
     * The relay configured for the whole installation, or null when unset.
     */
    public function systemAddress(): ?string
    {
        $address = SystemSetting::read(self::ADDRESS_KEY);

        return is_string($address) && trim($address) !== '' ? trim($address) : null;
    }

    /**
     * Whether relaying is switched on for this network.
     *
     * Off by default: a relay is a fallback for networks that need it, and
     * routing traffic through a third machine should be a deliberate choice.
     */
    public function enabledFor(Network $network): bool
    {
        return (bool) ($network->relay_settings['enabled'] ?? false);
    }

    /**
     * The token this device presents when registering with the relay.
     *
     * Returns null when the device has no registered public key — there is
     * nothing to bind a token to, and the relay addresses sessions by key.
     */
    public function tokenFor(Device $device): ?string
    {
        $publicKey = $device->currentKey()?->public_key;

        if ($publicKey === null) {
            return null;
        }

        $secret = SystemSetting::read(self::SECRET_KEY);

        if (! is_string($secret) || $secret === '') {
            return null;
        }

        $rawKey = base64_decode($publicKey, true);

        if ($rawKey === false || strlen($rawKey) !== 32) {
            return null;
        }

        // The relay verifies this with the same secret, so it can authorise a
        // device without ever contacting the control plane.
        return base64_encode(hash_hmac('sha256', $rawKey, $secret, true));
    }

    /**
     * The relay block for a device's peer map, or null when relaying is off.
     *
     * @return array{address: string, token: string}|null
     */
    public function forDevice(Device $device): ?array
    {
        $address = $this->addressFor($device->network);

        if ($address === null) {
            return null;
        }

        $token = $this->tokenFor($device);

        if ($token === null) {
            return null;
        }

        return ['address' => $address, 'token' => $token];
    }

    public function isConfigured(): bool
    {
        $address = SystemSetting::read(self::ADDRESS_KEY);
        $secret = SystemSetting::read(self::SECRET_KEY);

        return is_string($address) && $address !== '' && is_string($secret) && $secret !== '';
    }
}
