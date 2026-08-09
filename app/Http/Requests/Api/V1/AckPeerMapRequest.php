<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AckPeerMapRequest extends FormRequest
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
            'revision' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in(['applied', 'failed'])],
            'error' => ['nullable', 'string', 'max:2000', 'required_if:status,failed'],
        ];
    }
}
