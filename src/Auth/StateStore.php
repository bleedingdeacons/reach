<?php

declare(strict_types=1);

namespace Reach\Auth;

if (!defined('ABSPATH')) {
    exit;
}

use Guardian\State\StateStore as GuardianStateStore;

/**
 * Reach's view of the single-use OAuth state: what Guardian's
 * {@see GuardianStateStore} stores, plus where the sign-in lands afterwards
 * (`return_to`).
 *
 * The state, nonce and PKCE verifier — and their single-use semantics — are
 * Guardian's.
 *
 * The key prefix is the one this class always used, and Guardian stores
 * `return_to` flat beside its own fields, exactly as this class used to. So
 * a sign-in in flight across an upgrade still completes. A state issued by
 * an older version may also carry `device_redirect`, from when the Hand app
 * signed in through here; it is ignored.
 */
final class StateStore
{
    private const PREFIX = 'reach_oauth_state_';

    private readonly GuardianStateStore $store;

    public function __construct(?GuardianStateStore $store = null)
    {
        $this->store = $store ?? new GuardianStateStore(self::PREFIX);
    }

    /**
     * @return array{state: string, nonce: string, code_verifier: ?string}
     */
    public function issue(
        string $provider,
        string $returnTo,
        ?string $codeVerifier = null
    ): array {
        return $this->store->issue($provider, $codeVerifier, [
            'return_to' => $returnTo,
        ]);
    }

    /**
     * Consume a state. Returns the stored payload and deletes it —
     * single-use, so replaying the callback URL does not work.
     *
     * @return array{provider: string, nonce: string, return_to: string, code_verifier: ?string}|null
     */
    public function consume(string $state): ?array
    {
        $stored = $this->store->consume($state);
        if ($stored === null) {
            return null;
        }

        $returnTo = $stored['extra']['return_to'] ?? '';

        return [
            'provider'      => $stored['provider'],
            'nonce'         => $stored['nonce'],
            'return_to'     => is_string($returnTo) ? $returnTo : '',
            'code_verifier' => $stored['code_verifier'],
        ];
    }
}
