<?php

namespace App\Services\PeerMap;

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Models\AclRule;
use App\Support\Acl\Selector;

/**
 * Decides what one device is permitted to send to another.
 *
 * Evaluation order, for a given source/destination pair:
 *
 *   1. Rules are walked in ascending `position`.
 *   2. Every matching `allow` contributes its protocol and ports.
 *   3. The first matching `deny` ends evaluation — grants collected before it
 *      stand, and no later rule can add to them.
 *   4. A pair that matches no rule at all is denied.
 *
 * So a deny blocks everything ordered after it, which is what makes a broad
 * `deny * -> *` at a high position behave as a stop rule, while narrow allows
 * placed above it still work. Traffic is never permitted by omission.
 */
class AclEvaluator
{
    /**
     * Parsed selectors, keyed by rule id, so each rule is parsed once per
     * compilation rather than once per device pair.
     *
     * @var array<string, array{sources: list<Selector>, destinations: list<Selector>}>
     */
    private array $parsed = [];

    /**
     * What `$from` may send to `$to`. An empty list means denied.
     *
     * @param  iterable<AclRule>  $rules  In evaluation order.
     * @return list<AccessGrant>
     */
    public function grants(DeviceFacts $from, DeviceFacts $to, iterable $rules): array
    {
        $grants = [];

        foreach ($rules as $rule) {
            if (! $this->ruleMatches($rule, $from, $to)) {
                continue;
            }

            if ($rule->action === AclAction::Deny) {
                break;
            }

            $grants[] = new AccessGrant(
                protocol: $rule->protocol,
                ports: $this->portsFor($rule),
            );
        }

        return AccessGrant::normalise($grants);
    }

    private function ruleMatches(AclRule $rule, DeviceFacts $from, DeviceFacts $to): bool
    {
        $selectors = $this->selectorsFor($rule);

        return $this->anyMatches($selectors['sources'], $from)
            && $this->anyMatches($selectors['destinations'], $to);
    }

    /**
     * @param  list<Selector>  $selectors
     */
    private function anyMatches(array $selectors, DeviceFacts $facts): bool
    {
        foreach ($selectors as $selector) {
            if ($selector->matches($facts)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{sources: list<Selector>, destinations: list<Selector>}
     */
    private function selectorsFor(AclRule $rule): array
    {
        $key = (string) $rule->getKey();

        if (isset($this->parsed[$key])) {
            return $this->parsed[$key];
        }

        return $this->parsed[$key] = [
            'sources' => $this->parseAll($rule->sources ?? []),
            'destinations' => $this->parseAll($rule->destinations ?? []),
        ];
    }

    /**
     * Unparseable selectors are dropped rather than throwing.
     *
     * A malformed selector must never widen access, and a single bad rule left
     * over from an older schema must not take the whole network offline. The
     * form-level AclSelector rule is what stops them being saved.
     *
     * @param  array<int, mixed>  $raw
     * @return list<Selector>
     */
    private function parseAll(array $raw): array
    {
        $selectors = [];

        foreach ($raw as $value) {
            if (! is_string($value)) {
                continue;
            }

            if ($selector = Selector::tryParse($value)) {
                $selectors[] = $selector;
            }
        }

        return $selectors;
    }

    /**
     * @return list<int>|null
     */
    private function portsFor(AclRule $rule): ?array
    {
        if (! $rule->protocol->supportsPorts()) {
            return null;
        }

        $ports = array_values(array_filter(
            array_map(static fn ($port) => is_numeric($port) ? (int) $port : null, $rule->ports ?? []),
            static fn (?int $port) => $port !== null && $port >= 1 && $port <= 65535,
        ));

        return $ports === [] ? null : $ports;
    }

    /**
     * Convenience for callers that only need a yes/no answer.
     */
    public function permits(DeviceFacts $from, DeviceFacts $to, iterable $rules): bool
    {
        return $this->grants($from, $to, $rules) !== [];
    }

    /**
     * Reset the parsed-selector cache. Call between compilations of different
     * networks if reusing one evaluator instance.
     */
    public function flush(): void
    {
        $this->parsed = [];
    }

    /**
     * The protocol a rule with no explicit protocol is treated as.
     */
    public static function defaultProtocol(): AclProtocol
    {
        return AclProtocol::Any;
    }
}
