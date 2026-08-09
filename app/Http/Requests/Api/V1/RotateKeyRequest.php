<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\WireGuardPublicKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RotateKeyRequest extends FormRequest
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
            'public_key' => ['required', 'string', new WireGuardPublicKey, Rule::unique('device_keys', 'public_key')],
        ];
    }
}
