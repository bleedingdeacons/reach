<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;
use Guardian\ProviderRegistry;
use Guardian\Providers\OAuthProvider;
use Reach\Auth\StateStore;
use Guardian\VerifiedIdentity;
use Reach\Rest\OAuthController;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCookie;
use Reach\Session\SessionCsrf;
use Reach\Session\SessionRevocationList;
use Unity\Members\Interfaces\Member;
use Unity\Members\ResponderCertification;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use Reach\Tests\Fixtures\MemberStub;
use Unity\Testing\Doubles\InMemoryMemberRepository;

/**
 * Tests for the sign-in eligibility gate and the anonymised-email
 * refusal on OAuthController.
 *
 * Two behaviours are covered:
 *
 *  1. Sign-in must only mint a session for members whose Unity record
 *     has either {@see Member::isTwelfthStepper()} or
 *     {@see Member::isTelephoneResponder()} set. Anyone else —
 *     including verified OAuth identities that don't match a
 *     Reach-using member at all — is rejected at the controller
 *     boundary so downstream code can assume an authenticated session
 *     always belongs to an eligible member. The gate lives in the
 *     private `assertMemberAllowed` helper, exercised here directly
 *     via reflection; the same helper guards both the `callback` and
 *     `apple` entry points, so this coverage is representative of both.
 *
 *  2. When a provider proves an identity but only hands back an
 *     anonymised relay address Reach can't use as a contact email
 *     (e.g. a Facebook `*.facebook.com` relay), sign-in is refused
 *     with a `reach_email_required` error rather than a session being
 *     issued. This is driven end-to-end through `callback()` with a
 *     stub provider so the detector + controller wiring is covered as
 *     a unit.
 */

/**
 * Issue a real OAuth state token for $provider through the
 * controller's own StateStore, so callback() can consume it back
 * out the other side. Returns [state, nonce].
 *
 * @return array{0: string, 1: string}
 */
function seedState(OAuthController $controller, string $provider): array
{
    $ref = new \ReflectionProperty($controller, 'stateStore');
    // No setAccessible() call: it has been a no-op since PHP 8.1 and
    // PHP 8.5 deprecates it outright.
    /** @var StateStore $store */
    $store = $ref->getValue($controller);
    $tokens = $store->issue($provider, 'https://example.test/reach/find');
    return [$tokens['state'], $tokens['nonce']];
}

beforeEach(function () {
    // --- helpers ----------------------------------------------------------

    /**
     * Call the private eligibility gate and return its result
     * (null == allowed, WP_Error == denied).
     */
    $this->invokeGate = function (OAuthController $controller, VerifiedIdentity $identity): ?WP_Error {
        $ref = new \ReflectionMethod($controller, 'assertMemberAllowed');
        // No setAccessible() call: it has been a no-op since PHP 8.1 and
        // PHP 8.5 deprecates it outright.
        /** @var WP_Error|null $result */
        $result = $ref->invoke($controller, $identity);
        return $result;
    };

    $this->identity = function (string $email, string $provider = 'facebook'): VerifiedIdentity {
        return new VerifiedIdentity(
            email: $email,
            provider: $provider,
            sub: 'oauth-sub-42',
            providerEmail: $email,
        );
    };

    /**
     * @param array<int, Member> $members
     */
    $this->controllerWith = function (array $members, ?OAuthProvider $provider = null): OAuthController {
        $registry = new ProviderRegistry();
        if ($provider !== null) {
            $registry->register($provider);
        }

        $repository = new InMemoryMemberRepository($members);

        return new OAuthController(
            $registry,
            new StateStore(),
            new SessionCookie(),
            $repository,
            // Session-lifecycle collaborators. CurrentSession is what
            // sign-out revokes through, and the CSRF token is what a
            // cookie-authenticated write must present. Built over the
            // same member repository so an issued session resolves to
            // the same records the rest of the test sees.
            new CurrentSession(new SessionCookie(), $repository, new SessionRevocationList()),
            new SessionRevocationList(),
            new SessionCsrf(),
            new RateLimiter(),
            new SpyAuditLogger(),
        );
    };

    $this->stubMember = function (
        string $email,
        bool $twelfth,
        bool $responder,
        ResponderCertification $certification = ResponderCertification::None,
    ): Member {
        return new MemberStub(
            personalEmail: $email,
            twelfthStepper: $twelfth,
            telephoneResponder: $responder,
            responderCertification: $certification,
        );
    };

    // Each test gets a fresh transient/option store so OAuth state
    // tokens issued here don't leak between tests.
    WpState::$transients = [];
    WpState::$options    = [];
});

// --- eligibility gate -------------------------------------------------
test('gate rejects when no member matches the email', function () {
    $controller = ($this->controllerWith)(members: []);

    $result = ($this->invokeGate)($controller, ($this->identity)('nobody@example.com'));

    $this->assertInstanceOf(WP_Error::class, $result);
    $this->assertSame('reach_not_eligible', $result->get_error_code());
    $this->assertSame(403, $result->get_error_data()['status'] ?? null);
});

test('gate rejects member with neither role', function () {
    // A member exists for this email but has neither isTwelfthStepper
    // nor isTelephoneResponder set — e.g. a regular member who has
    // not opted into either outreach role. Reach is not for them.
    $member = ($this->stubMember)('regular@example.com', twelfth: false, responder: false);

    $controller = ($this->controllerWith)(members: [$member]);

    $result = ($this->invokeGate)($controller, ($this->identity)('regular@example.com'));

    $this->assertInstanceOf(WP_Error::class, $result);
    $this->assertSame('reach_not_eligible', $result->get_error_code());
});

test('gate accepts twelfth stepper member', function () {
    $member = ($this->stubMember)('twelfth@example.com', twelfth: true, responder: false);

    $controller = ($this->controllerWith)(members: [$member]);

    // null return from the gate == "sign-in may proceed".
    $this->assertNull(($this->invokeGate)($controller, ($this->identity)('twelfth@example.com')));
});

test('gate accepts certified telephone responder member', function () {
    // A responder is not necessarily a 12th-stepper, but a certified
    // one must still be allowed to sign in. If this test fails the
    // gate has slipped back to a 12th-stepper-only check.
    $member = ($this->stubMember)(
        'responder@example.com',
        twelfth: false,
        responder: true,
        certification: ResponderCertification::Certified,
    );

    $controller = ($this->controllerWith)(members: [$member]);

    $this->assertNull(($this->invokeGate)($controller, ($this->identity)('responder@example.com')));
});

test('gate rejects uncertified telephone responder member', function () {
    // A telephone responder who is not yet certified (still Pending)
    // is not cleared for the helpline and must be turned away, even
    // though the responder role itself is set.
    $member = ($this->stubMember)(
        'trainee@example.com',
        twelfth: false,
        responder: true,
        certification: ResponderCertification::Pending,
    );

    $controller = ($this->controllerWith)(members: [$member]);

    $result = ($this->invokeGate)($controller, ($this->identity)('trainee@example.com'));

    $this->assertInstanceOf(WP_Error::class, $result);
    $this->assertSame('reach_not_eligible', $result->get_error_code());
});

test('gate tells a suspended member so, even a twelfth stepper', function () {
    $member = ($this->stubMember)(
        'suspended@example.com',
        twelfth: true,
        responder: true,
        certification: ResponderCertification::Suspended,
    );
    $provider = new GateStubProvider(($this->identity)('suspended@example.com', 'facebook'));
    $controller = ($this->controllerWith)(members: [$member], provider: $provider);

    $result = ($this->invokeGate)($controller, ($this->identity)('suspended@example.com'));
    $this->assertInstanceOf(WP_Error::class, $result);
    $this->assertSame('reach_suspended', $result->get_error_code());

    [$state] = seedState($controller, 'facebook');
    $response = $controller->callback(new WP_REST_Request(['state' => $state, 'code' => 'code']));
    $this->assertInstanceOf(WP_REST_Response::class, $response);
    $this->assertStringContainsString('reach_error=suspended', (string) ($response->get_headers()['Location'] ?? ''));
});

// --- anonymised-email refusal ----------------------------------------
test('callback refuses anonymised relay address with email required', function () {
    // Facebook proved who the user is but only gave back a relay
    // address on *.facebook.com. There is no contactable email, so
    // the callback must refuse rather than mint a session — and it
    // must refuse before the eligibility gate even runs (we never
    // got a real address to look a member up by).
    //
    // The refusal is a friendly redirect back to the sign-in page
    // carrying ?reach_error=email_required (the template renders a
    // styled notice), NOT a raw WP_Error/JSON page.
    $relay = 'abc123hash@privaterelay.facebook.com';
    $provider = new GateStubProvider(($this->identity)($relay, 'facebook'));

    // A member *does* exist on the relay address; this proves the
    // refusal is driven by anonymisation, not by member eligibility.
    $member = ($this->stubMember)($relay, twelfth: true, responder: false);
    $controller = ($this->controllerWith)(members: [$member], provider: $provider);

    [$state] = seedState($controller, 'facebook');

    $result = $controller->callback(new WP_REST_Request([
        'state' => $state,
        'code'  => 'auth-code-xyz',
    ]));

    $this->assertInstanceOf(WP_REST_Response::class, $result);
    $this->assertSame(302, $result->get_status());
    $location = $result->get_headers()['Location'] ?? '';
    $this->assertStringContainsString('/reach/signin', $location);
    $this->assertStringContainsString('reach_error=email_required', $location);
});

test('callback accepts real address then runs eligibility gate', function () {
    // A real (non-relay) address from the provider must NOT trip the
    // email-required refusal — it should fall through to the
    // eligibility gate. Here the address matches no member, so the
    // gate rejects it and the user is redirected back to sign-in
    // with ?reach_error=not_eligible. Seeing that code (rather than
    // email_required) confirms a real address sailed past the
    // anonymisation check and into the gate.
    $provider = new GateStubProvider(($this->identity)('real-but-unknown@example.com', 'facebook'));
    $controller = ($this->controllerWith)(members: [], provider: $provider);

    [$state] = seedState($controller, 'facebook');

    $result = $controller->callback(new WP_REST_Request([
        'state' => $state,
        'code'  => 'auth-code-xyz',
    ]));

    $this->assertInstanceOf(WP_REST_Response::class, $result);
    $this->assertSame(302, $result->get_status());
    $location = $result->get_headers()['Location'] ?? '';
    $this->assertStringContainsString('/reach/signin', $location);
    $this->assertStringContainsString('reach_error=not_eligible', $location);
});

/**
 * Minimal server-side OAuthProvider that yields a fixed identity from
 * handleCallback(), so the controller's callback() path can be driven
 * without a real OAuth round-trip.
 */
final class GateStubProvider implements OAuthProvider
{
    public function __construct(private VerifiedIdentity $identity)
    {
    }

    public function name(): string
    {
        return $this->identity->provider;
    }
    public function isServerSide(): bool
    {
        return true;
    }
    public function requiresPkce(): bool
    {
        return false;
    }
    public function getAuthorizationUrl(string $state, string $nonce, string $redirectUri, ?string $codeVerifier = null): string
    {
        return 'https://provider.example/authorize';
    }
    public function handleCallback(string $code, string $nonce, string $redirectUri, ?string $codeVerifier = null): ?VerifiedIdentity
    {
        return $this->identity;
    }
    public function verifyIdToken(string $idToken, string $nonce): ?VerifiedIdentity
    {
        return null;
    }
}
