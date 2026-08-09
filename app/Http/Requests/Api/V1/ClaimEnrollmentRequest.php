<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\WireGuardPublicKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClaimEnrollmentRequest extends FormRequest
{
    /**
     * Enrollment is unauthenticated by design: the token in the body is the
     * credential.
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
            'token' => ['required', 'string', 'min:16', 'max:255'],

            'hostname' => ['required', 'string', 'max:253', 'regex:/^[A-Za-z0-9]([A-Za-z0-9\-\.]{0,251}[A-Za-z0-9])?$/'],
            'display_name' => ['nullable', 'string', 'max:255'],

            // Two devices sharing a public key would make WireGuard peers
            // ambiguous, so this is rejected at the edge rather than surfacing
            // as a constraint violation.
            'public_key' => ['required', 'string', new WireGuardPublicKey, Rule::unique('device_keys', 'public_key')],

            'os' => ['nullable', 'string', 'max:64'],
            'os_version' => ['nullable', 'string', 'max:64'],
            'arch' => ['nullable', 'string', 'max:32'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'ssh_user' => ['nullable', 'string', 'max:64', 'regex:/^[a-z_][a-z0-9_\-]*$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'hostname.regex' => 'The hostname must be a valid DNS label.',
            'ssh_user.regex' => 'The SSH user must be a valid POSIX username.',
        ];
    }
}
