<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the audit trail.
 *
 * Redaction happens here rather than at each call site, so a caller cannot leak
 * a secret by forgetting to strip it. BUILD_PLAN.md forbids ever persisting
 * private keys, raw enrollment tokens or bearer tokens.
 */
class AuditRecorder
{
    public const REDACTED = '[redacted]';

    /**
     * Attribute names whose values are never recorded. Matched as substrings of
     * the lower-cased key, so `wireguard_private_key` is caught by `private_key`.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'password',
        'token',
        'secret',
        'private_key',
        'privatekey',
        'authorization',
        'api_key',
        'credential',
        'plaintext',
    ];

    /**
     * Values that look like a credential regardless of the key they arrived
     * under — a defence against a secret being nested somewhere unexpected.
     *
     * @var list<string>
     */
    private const SENSITIVE_VALUE_PATTERNS = [
        '/^tnc_[A-Za-z0-9]{8,}$/',      // enrollment token plaintext
        '/^[0-9]+\|[A-Za-z0-9]{20,}$/', // Sanctum personal access token
    ];

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $context
     */
    public function record(
        AuditAction $action,
        ?Model $subject = null,
        array $changes = [],
        ?Model $actor = null,
        array $context = [],
    ): AuditEvent {
        $actor ??= $this->currentActor();

        return AuditEvent::create([
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor === null ? null : (string) $actor->getKey(),
            'actor_label' => $this->labelFor($actor) ?? 'system',
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject === null ? null : (string) $subject->getKey(),
            'subject_label' => $this->labelFor($subject),
            'changes' => $this->redact($changes) ?: null,
            'context' => $this->redact($this->requestContext() + $context) ?: null,
            'created_at' => Carbon::now(),
        ]);
    }

    /**
     * Whoever is driving the current request: a signed-in operator, an
     * authenticated device agent, or nobody for console and queue work.
     */
    private function currentActor(): ?Model
    {
        if ($user = Auth::guard('web')->user()) {
            return $user;
        }

        $apiUser = Auth::guard('sanctum')->user();

        return $apiUser instanceof Model ? $apiUser : null;
    }

    private function labelFor(?Model $model): ?string
    {
        return match (true) {
            $model === null => null,
            $model instanceof User => $model->email,
            $model instanceof Device => $model->displayLabel(),
            default => method_exists($model, 'auditLabel')
                ? $model->auditLabel()
                : class_basename($model).' '.$model->getKey(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function requestContext(): array
    {
        if (! app()->bound('request')) {
            return ['source' => 'console'];
        }

        $request = request();

        // Console and queue runs still have a Request object, synthesised from
        // globals, but no client address. That absence — rather than
        // runningInConsole(), which is also true under the test runner — is what
        // distinguishes a real HTTP request.
        if ($request->ip() === null) {
            return ['source' => 'console'];
        }

        return array_filter([
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'method' => $request->method(),
            'path' => $request->path(),
        ], fn ($value) => $value !== null);
    }

    /**
     * Recursively strip anything that looks like a secret.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $data[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->redact($value);

                continue;
            }

            if (is_string($value) && $this->isSensitiveValue($value)) {
                $data[$key] = self::REDACTED;
            }
        }

        return $data;
    }

    private function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isSensitiveValue(string $value): bool
    {
        foreach (self::SENSITIVE_VALUE_PATTERNS as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }

        return false;
    }
}
