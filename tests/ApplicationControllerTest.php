<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;
use Reach\Responders\GroupChoices;
use Reach\Rest\ApplicationController;
use Reach\Session\CurrentSession;
use Reach\Session\Session;
use Reach\Session\SessionCookie;
use Reach\Session\SessionCsrf;
use Reach\Session\SessionRevocationList;
use Reach\Tests\Fixtures\FakeMemberFactory;
use Reach\Tests\Fixtures\FakeMemberRevisor;
use Reach\Tests\Fixtures\MemberStub;
use Reach\Tests\Fixtures\StoringMemberRepository;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Unity\Members\Interfaces\Member;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\GroupStub;
use Unity\Testing\Doubles\InMemoryGroupRepository;
use WP_Error;
use WP_REST_Request;

/**
 * Tests for {@see ApplicationController} and the page that posts to it.
 *
 * The form is public, so beyond creating and moving members, what matters is
 * what it must not do: change the details of somebody already on record, or say
 * that they are.
 */

beforeEach(function () {
    $_COOKIE = [];
    $this->groups = new GroupChoices(new InMemoryGroupRepository([
        new GroupStub(id: 7, title: 'Southville'),
        new GroupStub(id: 8, title: 'bedminster & Ashton'),
        new GroupStub(id: 9, title: ' '),
    ]));
    $this->audit = new SpyAuditLogger();

    $this->with = function (Member ...$members): void {
        $this->members = new StoringMemberRepository([
            new MemberStub('mary@example.com', id: 42, anonymousName: 'Mary'),
            ...$members,
        ]);
        $cookie = new SessionCookie();
        $this->controller = new ApplicationController(
            $this->members,
            new FakeMemberFactory(),
            new FakeMemberRevisor(),
            $this->groups,
            new CurrentSession($cookie, $this->members, new SessionRevocationList()),
            new SessionCsrf(),
            new RateLimiter(),
            $this->audit,
        );
    };
    // Sign Mary in, before the controller is first used.
    $this->signIn = function (): string {
        $session = $this->sessionFor('mary@example.com');
        $_COOKIE[SessionCookie::COOKIE_NAME] = (new SessionCookie())->sign($session);

        return (new SessionCsrf())->mint($session);
    };
    $this->apply = fn (array $changes = []) => $this->controller->apply(new WP_REST_Request($changes + [
        'name'   => 'Nina',
        'mobile' => '07700 900123',
        'email'  => 'nina@example.com',
        'group'  => 7,
    ]));

    ($this->with)();
});

function applicant(ResponderCertification $certification, bool $responder = true, int $homeGroup = 88): MemberStub
{
    return new MemberStub(
        personalEmail: 'nina@example.com',
        twelfthStepper: false,
        telephoneResponder: $responder,
        id: 5,
        responderCertification: $certification,
        anonymousName: 'Nina B',
        homeGroup: $homeGroup,
        mobileNumber: '07700 900999',
    );
}

// ── Somebody new ──────────────────────────────────────────────────────

test('somebody new becomes a member who has applied, and is not verified', function () {
    $result = ($this->apply)(['email' => ' Nina@Example.com ']);
    $member = $this->members->findByEmail('nina@example.com');

    expect($result->get_data())->toBe(['received' => true])
        ->and($this->members->count())->toBe(2)
        ->and($member->getAnonymousName())->toBe('Nina')
        ->and($member->getMobileNumber())->toBe('07700 900123')
        ->and($member->getPersonalEmail())->toBe('nina@example.com')
        ->and($member->getHomeGroup())->toBe(7)
        ->and($member->isTelephoneResponder())->toBeTrue()
        ->and($member->isTwelfthStepper())->toBeFalse()
        ->and($member->isGdprAccepted())->toBeFalse()
        ->and($member->isVerified())->toBeFalse()
        ->and($member->getAssignedPanellist())->toBe(0)
        ->and($member->getResponderCertification())->toBe(ResponderCertification::Applied)
        ->and($this->audit->entries)->toHaveCount(1)
        ->and(json_encode($this->audit->entries))->toContain('caller:unknown;result:Applied with the Apply form');
});

test('somebody signed in is named as recommending them', function () {
    ($this->signIn)();
    ($this->apply)();

    expect($this->members->findByEmail('nina@example.com')->isVerified())->toBeFalse()
        ->and(json_encode($this->audit->entries))->toContain('caller:Mary#42;result:Recommended"');
});

// ── A name already in use ─────────────────────────────────────────────

/** Nina B as applicant() has her on record, with a new email address. */
const NINA_B = ['name' => ' nina b ', 'mobile' => '+44 (0)7700 900999', 'email' => 'new@example.com', 'group' => 8];

test('a member is recognised by name, mobile number and home group together', function () {
    ($this->with)(
        new MemberStub('other@example.com', id: 4, anonymousName: 'Nina B', homeGroup: 7),
        applicant(ResponderCertification::None, homeGroup: 8),
    );

    $result = ($this->apply)(NINA_B);
    $member = $this->members->findById(5);

    expect($result->get_data())->toBe(['received' => true])
        ->and($this->members->count())->toBe(3)
        ->and($member->getResponderCertification())->toBe(ResponderCertification::Applied)
        ->and($member->getPersonalEmail())->toBe('nina@example.com', 'or the sender could sign in as them')
        ->and($member->isVerified())->toBeTrue()
        ->and($this->members->findById(4)->getResponderCertification())->toBe(ResponderCertification::None)
        ->and(json_encode($this->audit->entries))
        ->toContain('Applied with the Apply form, giving a different email address');
});

test('a member recognised that way is left alone at any later stage', function () {
    $member = applicant(ResponderCertification::Certified, homeGroup: 8);
    ($this->with)($member);

    expect(($this->apply)(NINA_B)->get_data())->toBe(['received' => true])
        ->and($this->members->findById(5))->toBe($member)
        ->and($this->members->count())->toBe(2)
        ->and($this->audit->entries)->toBe([]);
});

test('a name in use is refused when the rest does not match', function (array $changes) {
    $member = applicant(ResponderCertification::None, homeGroup: 8);
    ($this->with)($member);

    $result = ($this->apply)($changes + NINA_B);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_data()['status'])->toBe(422)
        ->and($result->get_error_data()['fields']['name'])->toContain('already in use')
        ->and($this->members->findById(5))->toBe($member)
        ->and($this->members->count())->toBe(2);
})->with([
    'another mobile'     => [['mobile' => '07700 900111']],
    'another home group' => [['group' => 7]],
    // Accepting this one would tell the sender that the address is a member's.
    'their own email'    => [['mobile' => '07700 900111', 'email' => 'nina@example.com']],
]);

// ── Somebody already on record ────────────────────────────────────────

test('a member who has not started moves to applied, and nothing else changes', function (bool $responder) {
    ($this->with)(applicant(ResponderCertification::None, $responder));

    $result = ($this->apply)(['name' => 'Somebody Else', 'email' => 'NINA@example.com']);
    $member = $this->members->findById(5);

    expect($result->get_data())->toBe(['received' => true])
        ->and($this->members->count())->toBe(2)
        ->and($member->getResponderCertification())->toBe(ResponderCertification::Applied)
        ->and($member->isTelephoneResponder())->toBeTrue()
        ->and($member->getAnonymousName())->toBe('Nina B')
        ->and($member->getMobileNumber())->toBe('07700 900999')
        ->and($member->getHomeGroup())->toBe(88)
        ->and($this->audit->entries)->toHaveCount(1);
})->with(['already a responder' => [true], 'not yet a responder' => [false]]);

test('a member at any other stage is left exactly as they are', function (ResponderCertification $stage) {
    $member = applicant($stage);
    ($this->with)($member);

    expect(($this->apply)()->get_data())->toBe(['received' => true])
        ->and($this->members->findById(5))->toBe($member)
        ->and($this->members->count())->toBe(2)
        ->and($this->audit->entries)->toBe([]);
})->with([
    'applied'     => [ResponderCertification::Applied],
    'in training' => [ResponderCertification::InTraining],
    'suspended'   => [ResponderCertification::Suspended],
    'pending'     => [ResponderCertification::Pending],
    'certified'   => [ResponderCertification::Certified],
]);

// ── Refusals ──────────────────────────────────────────────────────────

test('each mistake is reported against its field, and nothing is saved', function (array $changes, array $fields) {
    $result = ($this->apply)($changes);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_data()['status'])->toBe(422)
        ->and(array_keys($result->get_error_data()['fields']))->toBe($fields)
        ->and($this->members->count())->toBe(1);
})->with([
    'nothing filled in'     => [['name' => '', 'mobile' => '', 'email' => '', 'group' => 0], ['name', 'mobile', 'email', 'group']],
    'a name too long'       => [['name' => str_repeat('é', 101)], ['name']],
    'a bad mobile'          => [['mobile' => '07700 900'], ['mobile']],
    'a bad email'           => [['email' => 'nina at example'], ['email']],
    'an intergroup address' => [['email' => 'chair@aa-bristol.org'], ['email']],
    'an unknown group'      => [['group' => 99], ['group']],
    'a group with no name'  => [['group' => 9], ['group']],
]);

test('a save that fails is reported', function (string $how, ?MemberStub $existing) {
    ($this->with)(...($existing !== null ? [$existing] : []));
    $this->members->{$how} = true;

    expect(($this->apply)()->get_error_data()['status'])->toBe(500)
        ->and($this->audit->entries)->toBe([]);
})->with(['writesFail', 'writesAreIgnored'])->with([
    'somebody new' => [null],
    'a member'     => [fn () => applicant(ResponderCertification::None)],
]);

test('another site cannot send the form', function () {
    $request = new WP_REST_Request([]);
    expect($this->controller->maySend($request))->toBeTrue();

    $request->set_header('Origin', 'https://elsewhere.example');
    expect($this->controller->maySend($request)->get_error_data()['status'])->toBe(403);
});

test('nothing is recorded in the name of somebody signed in without their token', function () {
    $token = ($this->signIn)();
    $request = new WP_REST_Request([]);
    expect($this->controller->maySend($request)->get_error_data()['status'])->toBe(403);

    $request->set_header(SessionCsrf::HEADER, $token);
    expect($this->controller->maySend($request))->toBeTrue();
});

test('too many applications from one address are refused', function () {
    for ($i = 0; $i < 20; $i++) {
        expect(($this->apply)())->not->toBeInstanceOf(WP_Error::class);
    }

    expect(($this->apply)()->get_error_data()['status'])->toBe(429);
});

test('the route is public, but not to other sites', function () {
    WpState::$restRoutes = [];
    $this->controller->registerRoutes();

    expect(WpState::$restRoutes)->toHaveCount(1)
        ->and(WpState::$restRoutes[0]['route'])->toBe('/applications')
        ->and(WpState::$restRoutes[0]['args']['methods'])->toBe('POST')
        ->and(WpState::$restRoutes[0]['args']['permission_callback'])->toBe([$this->controller, 'maySend']);
});

// ── The page ──────────────────────────────────────────────────────────

/** @param array<int, string> $groups */
function renderApplyPage(array $groups, ?Session $session = null): string
{
    $sessionToken = $session !== null ? 'the-token' : '';
    defined('REACH_PLUGIN_URL') || define('REACH_PLUGIN_URL', 'https://example.test/wp-content/plugins/reach/');
    defined('REACH_VERSION') || define('REACH_VERSION', '0.0.0-test');

    ob_start();
    try {
        require dirname(__DIR__) . '/templates/apply.php';
    } finally {
        $html = (string) ob_get_clean();
    }

    return $html;
}

test('the form is for applying, or for recommending once signed in', function () {
    expect(renderApplyPage([]))
        ->toContain('<h1 class="reach-title">Apply</h1>', 'we have your application', '/reach/signin"')
        ->not->toContain('Recommend', '/reach/home"')
        ->and(renderApplyPage([], $this->sessionFor('mary@example.com')))
        ->toContain('<h1 class="reach-title">Recommend</h1>', 'we have your recommendation', '/reach/home"', 'sessionToken: "the-token"')
        ->not->toContain('/reach/signin"');
});

test('the form lists the named groups in order', function () {
    $groups = $this->groups->all();
    $html = renderApplyPage($groups);

    expect($groups)->toBe([8 => 'bedminster & Ashton', 7 => 'Southville'])
        ->and($html)->toContain(
            'id="reach-apply-name"',
            'id="reach-apply-mobile"',
            'id="reach-apply-email"',
            '<option value="8">bedminster &amp; Ashton</option>',
            '<option value="7">Southville</option>',
        );
});
