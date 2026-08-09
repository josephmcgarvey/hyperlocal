<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\EndpointType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reported_at' => ['nullable', 'date'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'os_version' => ['nullable', 'string', 'max:64'],

            'endpoints' => ['nullable', 'array', 'max:16'],
            'endpoints.*.address' => ['required', 'ip'],
            'endpoints.*.port' => ['required', 'integer', 'between:1,65535'],
            'endpoints.*.type' => ['nullable', Rule::enum(EndpointType::class)],
            'endpoints.*.priority' => ['nullable', 'integer', 'between:0,1000'],
        ];
    }
}
