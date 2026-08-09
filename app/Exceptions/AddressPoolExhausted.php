<?php

namespace App\Exceptions;

use App\Models\Network;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AddressPoolExhausted extends RuntimeException
{
    /**
     * An exhausted pool is an operator problem, not an agent one: the request
     * was well-formed and retrying it verbatim will work once the pool is
     * widened or a device is removed.
     */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'The network has no addresses available. Contact an operator.',
        ], 409);
    }

    public function __construct(
        public readonly Network $network,
        public readonly int $family,
    ) {
        parent::__construct(sprintf(
            'Network [%s] has no free IPv%d addresses left in pool %s.',
            $network->slug,
            $family,
            $family === 4 ? $network->ipv4_cidr : (string) $network->ipv6_cidr,
        ));
    }
}
