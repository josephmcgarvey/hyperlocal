<?php

namespace App\Actions\Enrollment;

use App\Models\Device;

/**
 * The outcome of a successful claim.
 *
 * The bearer token is present only in memory, on its way to the agent; only its
 * hash is persisted.
 */
final readonly class EnrollmentResult
{
    public function __construct(
        public Device $device,
        public string $bearerToken,
        public ?string $bearerTokenExpiresAt,
    ) {}
}
