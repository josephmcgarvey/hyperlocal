<?php

namespace App\Http\Middleware;

use App\Services\Api\IdempotencyStore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replays a stored response for a repeated `Idempotency-Key`.
 *
 * This runs as middleware rather than inside the controller because the replay
 * has to happen before validation. A retried enrollment carries the same public
 * key the first attempt already registered, so a controller-level check would
 * never be reached — the unique rule would reject the retry as a duplicate.
 */
class IdempotentRequest
{
    public function __construct(private readonly IdempotencyStore $store) {}

    public function handle(Request $request, Closure $next, string $endpoint): Response
    {
        if ($replay = $this->store->replay($request, $endpoint)) {
            return $replay;
        }

        $response = $next($request);

        // Only successful responses are remembered: a rejected request should be
        // retryable once the caller has corrected it.
        if ($response instanceof JsonResponse && $response->isSuccessful()) {
            return $this->store->remember($request, $endpoint, $response);
        }

        return $response;
    }
}
