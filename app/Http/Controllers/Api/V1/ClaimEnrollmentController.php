<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Enrollment\ClaimEnrollment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ClaimEnrollmentRequest;
use App\Http\Resources\Api\V1\EnrollmentResultResource;
use Illuminate\Http\JsonResponse;

class ClaimEnrollmentController extends Controller
{
    public function __construct(private readonly ClaimEnrollment $claim) {}

    /**
     * Retries are handled by the `idempotent` middleware, which runs ahead of
     * this controller's validation.
     */
    public function __invoke(ClaimEnrollmentRequest $request): JsonResponse
    {
        $result = $this->claim->handle(
            $request->string('token')->toString(),
            $request->safe()->except('token'),
        );

        return (new EnrollmentResultResource($result))
            ->response()
            ->setStatusCode(201);
    }
}
