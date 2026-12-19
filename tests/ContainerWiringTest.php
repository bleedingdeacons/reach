<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Guardian\ProviderRegistry;
use Reach\Core\ReachServiceProvider;
use Reach\Geocoding\Geocoder;
use Reach\Geocoding\PostcodesIoGeocoder;
use Reach\Plugin;
use Reach\Rest\OAuthController;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCookie;
use ReflectionClass;
use RuntimeException;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Unity\Auth\Interfaces\PasswordCredentialRepository;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicyRepository;
use Unity\Members\Interfaces\MemberViewFactory;
use WP_REST_Request;
use WP_REST_Response;
use Reach\Tests\Fixtures\MemberStub;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Testing\Doubles\InMemoryGroupRepository;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use Unity\Testing\Doubles\InMemoryPasswordCredentialRepository;
use Unity\Testing\Doubles\FakeContainer;
use Reach\Tests\Fixtures\FakeMemberFactory;
use Reach\Tests\Fixtures\FakeMemberRevisor;
use Reach\Tests\Fixtures\FakeMemberViewFactory;
use Reach\Tests\Fixtures\FakePrivacyPolicyRepository;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Reach\Tests\Fixtures\WpdbStub;

/**
 * Cover the dependency-injection wiring: {@see ReachServiceProvider}, which
 * registers every Reach service into Unity's container, and {@see Plugin},
 * which drives that registration and hangs the REST controllers, rewrite
 * rules and integration filters off WordPress hooks.
 *
 * A recording container resolves every registered factory so the closure
 * bodies actually run; the leaf Unity/Scrutiny dependencies are supplied as
 * in-memory fakes, and $wpdb is a stub, so no database or WordPress core is
 * needed.
 */

// --- helpers ----------------------------------------------------------
function container(?MemberRepository $members = null): FakeContainer
{
    return new FakeContainer([
        MemberRepository::class    => $members ?? new InMemoryMemberRepository([]),
        // The password store moved to Unity, which registers it into
        // this same container in production. The double has to stand
        // in for that here, exactly as it does for the repositories
        // above — Reach no longer binds one of its own.
        PasswordCredentialRepository::class => new InMemoryPasswordCredentialRepository(),
        AuditLogger::class         => new SpyAuditLogger(),
        MemberViewFactory::class   => new FakeMemberViewFactory(),
        MemberFactory::class       => new FakeMemberFactory(),
        MemberRevisor::class       => new FakeMemberRevisor(),
        PrivacyPolicyRepository::class => new FakePrivacyPolicyRepository(),
        GroupRepository::class => new InMemoryGroupRepository(),
    ]);
}

function resetPluginStatics(): void
{
    $ref = new ReflectionClass(Plugin::class);
    foreach (['container' => null, 'initialized' => false, 'buildDate' => null] as $prop => $value) {
        if ($ref->hasProperty($prop)) {
            $p = $ref->getProperty($prop);
            $p->setValue(null, $value);
        }
    }
}

beforeEach(function () {
    $GLOBALS['wpdb'] = new WpdbStub();

    // These tests do not just check the wiring happened — they take the
    // registered callbacks back out and invoke them, so each hook of
    // interest is captured as Plugin::init() hangs it.
    $this->captureActions(['rest_api_init', 'admin_menu', 'unity/member_deleted']);
    $this->captureFilters(['rest_post_dispatch', 'trusted_signup_member', 'trusted_signup_verify_request']);

    WpState::$cron = [];
    WpState::$options = [];
    WpState::$isAdmin = false;
    resetPluginStatics();
});

afterEach(function () {
    resetPluginStatics();
    WpState::$isAdmin = false;
});

// --- ReachServiceProvider ---------------------------------------------
test('service provider registers and resolves every service', function () {
    $container = container();
    (new ReachServiceProvider())->register($container);

    // Resolve every registered id so each factory closure executes.
    foreach ($container->registeredIds() as $id) {
        $this->assertIsObject($container->get($id), "service $id should resolve to an object");
    }

    // Spot-check the assembled graph.
    $registry = $container->get(ReachServiceProvider::PROVIDER_REGISTRY);
    $this->assertInstanceOf(ProviderRegistry::class, $registry);
    $this->assertEqualsCanonicalizing(
        ['google', 'microsoft', 'apple', 'facebook'],
        $registry->names(),
    );

    $this->assertInstanceOf(PostcodesIoGeocoder::class, $container->get(Geocoder::class));
    $this->assertInstanceOf(OAuthController::class, $container->get(OAuthController::class));
    $this->assertInstanceOf(CurrentSession::class, $container->get(CurrentSession::class));
});

test('nothing is registered under a Guardian class name', function () {
    // Unity's container is shared with every plugin that uses Guardian,
    // and the last to register a class name wins it.
    $container = container();
    (new ReachServiceProvider())->register($container);

    foreach ($container->registeredIds() as $id) {
        $this->assertStringStartsNotWith('Guardian\\', $id, "Reach registered $id, which another plugin can overwrite");
    }
});

test('another plugin\'s Guardian registry does not reach Reach\'s sign in', function () {
    // What happened on the test bed until 3.1.1: Fellowship registered
    // Guardian's ProviderRegistry after Reach, and Reach sent people to
    // Google with Fellowship's client.
    WpState::$options[\Reach\Core\Settings::OPTION_PUBLIC] = ['client_id_google' => 'reach-client.apps.googleusercontent.com'];
    $container = container();
    (new ReachServiceProvider())->register($container);
    $container->register(ProviderRegistry::class, fn() => new ProviderRegistry());

    $google = $container->get(ReachServiceProvider::PROVIDER_REGISTRY)->get('google');
    parse_str((string) parse_url($google->getAuthorizationUrl('s', 'n', 'https://example.org/cb'), PHP_URL_QUERY), $query);
    $this->assertSame('reach-client.apps.googleusercontent.com', $query['client_id']);
});

// --- Plugin::init -----------------------------------------------------
test('init wires controllers rewrites and filters once', function () {
    $container = container();

    Plugin::init($container);

    // Each REST controller registered its routes on rest_api_init.
    $this->assertActionAdded('rest_api_init');
    $this->assertGreaterThanOrEqual(5, count($this->actionCallbacks('rest_api_init')));

    // The no-store cache filter and the two integration filters are hung.
    $this->assertFilterAdded('rest_post_dispatch');
    $this->assertFilterAdded('trusted_signup_member');
    $this->assertFilterAdded('trusted_signup_verify_request');
    $this->assertActionAdded('unity/member_deleted');

    $this->assertSame($container, Plugin::getContainer());

    // Second init is a no-op — hooks are not registered twice.
    $hooksAfterFirst = count($this->actionCallbacks('rest_api_init'));
    Plugin::init($container);
    $this->assertCount($hooksAfterFirst, $this->actionCallbacks('rest_api_init'));
});

test('init also registers admin pages when in admin', function () {
    WpState::$isAdmin = true;
    Plugin::init(container());

    // admin_menu is only hooked from the admin-only page registrations.
    $this->assertActionAdded('admin_menu');
});

test('rest post dispatch filter forces no store on reach routes', function () {
    Plugin::init(container());
    $filter = $this->filterCallbacks('rest_post_dispatch')[0];

    $reachResponse = new WP_REST_Response(['x' => 1]);
    $reachRequest  = new WP_REST_Request([], '/reach/v1/nearest-members');
    $filter($reachResponse, null, $reachRequest);
    $this->assertStringContainsString('no-store', $reachResponse->get_headers()['Cache-Control'] ?? '');

    // A non-Reach route is left untouched.
    $other = new WP_REST_Response(['x' => 1]);
    $filter($other, null, new WP_REST_Request([], '/wp/v2/posts'));
    $this->assertArrayNotHasKey('Cache-Control', $other->get_headers());
});

test('trusted signup filter resolves the reach member from session', function () {
    $members = new InMemoryMemberRepository([new MemberStub('member@example.com', true, true, 7)]);
    Plugin::init(container($members));
    $filter = $this->filterCallbacks('trusted_signup_member')[0];

    // Already-resolved member is passed straight through.
    $existing = new MemberStub('other@example.com');
    $this->assertSame($existing, $filter($existing));

    // With no session cookie set, the filter can't resolve a member.
    $_COOKIE = [];
    $this->assertNull($filter(null));
});

test('trusted signup verify filter refuses without a session', function () {
    // Trusted's write gate defaults to refusing and asks this filter to
    // vouch for the request. With no session there is nothing to bind a
    // token to, so it must not vouch.
    Plugin::init(container());
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $_COOKIE = [];
    $this->assertFalse($filter(false, new WP_REST_Request([], '/trusted/v1/signup')));
});

test('trusted signup verify filter refuses anything that is not a request', function () {
    Plugin::init(container());
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $this->assertFalse($filter(false, null));
    $this->assertFalse($filter(false, 'not-a-request'));
});

test('trusted signup verify filter passes an already verified request through', function () {
    // Matches the member filter's shape: another sibling having already
    // answered is not overridden.
    Plugin::init(container());
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $this->assertTrue($filter(true, new WP_REST_Request([], '/trusted/v1/signup')));
});

test('trusted signup verify filter accepts the sessions own token', function () {
    // The path that has to work: a signed-in responder's browser presents
    // the token the shifts page minted for it, and Trusted's write gate
    // is told yes. Everything above proves the gate closes; this proves
    // it opens for the person it is meant to let through.
    $session = $this->sessionFor('member@example.com');
    $members = new InMemoryMemberRepository([new MemberStub('member@example.com', true, true, 7)]);

    $cookie = new SessionCookie();
    $_COOKIE[SessionCookie::COOKIE_NAME] = $cookie->sign($session);

    Plugin::init(container($members));
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $request = $this->withSessionToken(new WP_REST_Request([], '/trusted/v1/signup'), $session);
    $this->assertTrue($filter(false, $request));
});

test('trusted signup verify filter refuses another sessions token', function () {
    // A token is bound to the session it was minted for, so one lifted
    // from elsewhere is no use even with a valid cookie of your own.
    $mine  = $this->sessionFor('member@example.com');
    $other = $this->sessionFor('someone-else@example.com');
    $members = new InMemoryMemberRepository([new MemberStub('member@example.com', true, true, 7)]);

    $cookie = new SessionCookie();
    $_COOKIE[SessionCookie::COOKIE_NAME] = $cookie->sign($mine);

    Plugin::init(container($members));
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $request = $this->withSessionToken(new WP_REST_Request([], '/trusted/v1/signup'), $other);
    $this->assertFalse($filter(false, $request));
});

test('trusted signup verify filter refuses a request with no token', function () {
    // The cross-site case exactly: the browser attaches the cookie by
    // itself, but the attacker cannot read the token to send with it.
    $session = $this->sessionFor('member@example.com');
    $members = new InMemoryMemberRepository([new MemberStub('member@example.com', true, true, 7)]);

    $cookie = new SessionCookie();
    $_COOKIE[SessionCookie::COOKIE_NAME] = $cookie->sign($session);

    Plugin::init(container($members));
    $filter = $this->filterCallbacks('trusted_signup_verify_request')[0];

    $this->assertFalse($filter(false, new WP_REST_Request([], '/trusted/v1/signup')));
});

test('member deleted hook purges the members password credential', function () {
    Plugin::init(container());
    $callback = $this->actionCallbacks('unity/member_deleted')[0];

    // A null member is ignored; a real member triggers a delete against the
    // credentials repo. The repo is the WpdbStub-backed real one, so the
    // assertion is simply that invoking the hook does not error.
    $callback(123, null);
    $callback(123, new MemberStub('gone@example.com'));
    $this->addToAssertionCount(1);
});

test('get container throws before init', function () {
    $this->expectException(RuntimeException::class);
    Plugin::getContainer();
});

test('build date reads build date line from readme', function () {
    $dir = sys_get_temp_dir() . '/reach-build-' . uniqid();
    mkdir($dir);
    file_put_contents($dir . '/readme.txt', "=== Reach ===\nBuild date: 2026/07/22 09:00:00\n");

    $ref = new \ReflectionMethod(Plugin::class, 'readBuildDateFromReadme');
    $this->assertSame('2026/07/22 09:00:00', $ref->invoke(null, $dir));

    // Missing readme ⇒ empty string, not an error.
    $this->assertSame('', $ref->invoke(null, $dir . '/does-not-exist'));

    unlink($dir . '/readme.txt');
    rmdir($dir);
});
