<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A previously returned response, replayed when an agent retries a request it
 * never saw the answer to.
 */
#[Fillable(['key', 'endpoint', 'response_status', 'response_body', 'created_at'])]
class IdempotencyKey extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
