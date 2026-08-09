<?php

namespace App\Http\Resources\Api\V1;

use App\Actions\Enrollment\EnrollmentResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The one and only time the device's bearer token is transmitted.
 *
 * @mixin EnrollmentResult
 */
class EnrollmentResultResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var EnrollmentResult $result */
        $result = $this->resource;

        return [
            'device' => (new DeviceResource($result->device))->toArray($request),
            'credential' => [
                'token' => $result->bearerToken,
                'expires_at' => $result->bearerTokenExpiresAt,
                'type' => 'Bearer',
            ],
        ];
    }
}
