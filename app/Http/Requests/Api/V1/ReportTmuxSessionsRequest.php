<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ReportTmuxSessionsRequest extends FormRequest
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
            'sessions' => ['present', 'array', 'max:100'],
            'sessions.*.name' => ['required', 'string', 'max:255'],
            'sessions.*.windows' => ['nullable', 'integer', 'between:0,1000'],
            'sessions.*.attached' => ['nullable', 'boolean'],
            'sessions.*.working_directory' => ['nullable', 'string', 'max:255'],
            'sessions.*.last_activity_at' => ['nullable', 'date'],
        ];
    }
}
