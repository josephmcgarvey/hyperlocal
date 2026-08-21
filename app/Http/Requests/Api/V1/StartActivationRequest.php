<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\SshUsername;
use App\Rules\WireGuardPublicKey;
use Illuminate\Foundation\Http\FormRequest;

class StartActivationRequest extends FormRequest
{
    /**
     * Unauthenticated: a machine with no credential is precisely the case this
     * exists for. Nothing is granted until an operator approves.
     */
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
            'public_key' => ['required', 'string', new WireGuardPublicKey],
            'hostname' => ['nullable', 'string', 'max:253'],
            'os' => ['nullable', 'string', 'max:64'],
            'arch' => ['nullable', 'string', 'max:32'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'ssh_user' => ['nullable', 'string', 'max:64', new SshUsername],
        ];
    }
}
