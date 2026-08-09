<?php

namespace App\Services\Api;

use App\Models\IdempotencyKey;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Replays a previously computed response when an agent retries a request whose
 * answer it never received.
 *
 * This matters most for enrollment: without it, a network timeout after the
 * server has already consumed a one-use token leaves the agent unable to enrol
 * and the operator having to mint a new token.
 */
class IdempotencyStore
{
    public const HEADER = 'Idempotency-Key';

    /**
     * The stored response for this request, if it has been seen before.
     */
    public function replay(Request $request, string $endpoint): ?JsonResponse
    {
        $key = $this->keyFor($request);

        if ($key === null) {
            return null;
        }

        $record = IdempotencyKey::where('endpoint', $endpoint)->where('key', $key)->first();

        return $record === null
            ? null
            : $this->toResponse($record);
    }

    /**
     * Remember a response so a retry can be answered without repeating the work.
     */
    public function remember(Request $request, string $endpoint, JsonResponse $response): JsonResponse
    {
        $key = $this->keyFor($request);

        if ($key === null) {
            return $response;
        }

        try {
            IdempotencyKey::create([
                'key' => $key,
                'endpoint' => $endpoint,
                'response_status' => $response->getStatusCode(),
                'response_body' => json_decode($response->getContent() ?: '{}', true),
                'created_at' => Carbon::now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request with the same key won the race; its stored
            // response is the authoritative one.
            $record = IdempotencyKey::where('endpoint', $endpoint)->where('key', $key)->first();

            if ($record !== null) {
                return $this->toResponse($record);
            }
        }

        return $response;
    }

    private function keyFor(Request $request): ?string
    {
        $key = $request->header(self::HEADER);

        return is_string($key) && $key !== '' ? substr($key, 0, 255) : null;
    }

    private function toResponse(IdempotencyKey $record): JsonResponse
    {
        return response()
            ->json($record->response_body, $record->response_status)
            ->header('Idempotent-Replay', 'true');
    }
}
