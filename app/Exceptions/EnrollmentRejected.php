<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An enrollment claim that could not be honoured.
 *
 * The caller is always told the same thing. The specific reason — unknown,
 * expired, revoked, already consumed — is recorded in the audit trail but never
 * returned, so a prober cannot use the endpoint to distinguish a token that
 * once existed from one that never did.
 */
class EnrollmentRejected extends Exception
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $tokenId = null,
    ) {
        parent::__construct('Enrollment token is not valid.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Enrollment token is not valid.',
        ], 422);
    }
}
