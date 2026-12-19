<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;
use Reach\Responders\GroupChoices;
use Reach\Rest\ApplicationController;
use Reach\Session\Session;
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
 * what it must not do: change somebody already on record, or say that they are.
 */

beforeEach(function () {
    $this->groups = new GroupChoices(new InMemoryGroupRepository([
        new GroupStub(id: 7, title: 'Southville'),
        new GroupStub(id: 8, title: 'bedminster & Ashton'),
        new GroupStub(id: 9, title: ' '),
    ]));
    $this->audit = new SpyAuditLogger();

    $this->with = function (Member ...$members): void {
        $this->members = new StoringMemberRepository($members);
        $this->controller = new ApplicationController(
            $this->members,
            new FakeMemberFactory(),
            new FakeMemberRevisor(),
            $this->groups,
            new RateLimiter(),
            $this->audit,
        );
    };
    $this->apply = fn (array $changes = []) => $this->controller->apply(new WP_REST_Request($changes + [
        'name'   => 'Nina',
        'mobile' => '07700 900123',
        'email'  => 'nina@example.com',
        'group'  => 7,
    ]));

    ($this->with)();
});

function applicant(ResponderCertification $certification, bool $responder = true): MemberStub
{
    return new MemberStub(
        personalEmail: 'nina@example.com',
        twelfthStepper: false,
        telephoneResponder: $responder,
        id: 5,
        responderCertification: $certification,
        anonymousName: 'Nina B',
        homeGroup: 88,
        mobileNumber: '07700 900999',
    );
}

// ── Somebody new ──────────────────────────────────────────────────────

test('somebody new becomes a member who has applied', function () {
    $result = ($this->apply)(['email' => ' Nina@Example.com ']);
    $member = $this->members->findByEmail('nina@example.com');

    expect($result->get_data())->toBe(['received' => true])
        ->and($this->members->count())->toBe(1)
        ->and($member->getAnonymousName())->toBe('Nina')
        ->and($member->getMobileNumber())->toBe('07700 900123')
        ->and($member->getPersonalEmail())->toBe('nina@example.com')
        ->and($member->getHomeGroup())->toBe(7)
        ->and($member->isTelephoneResponder())->toBeTrue()
        ->and($member->isTwelfthStepper())->toBeFalse()
        ->and($member->isGdprAccepted())->toBeFalse()
        ->and($member->getAssignedPanellist())->toBe(0)
        ->and($member->getResponderCertification())->toBe(ResponderCertification::Applied)
        ->and($this->audit->entries)->toHaveCount(1);
});

test('a name already in use is numbered, not refused', function () {
    ($this->with)(
        new MemberStub('a@example.com', id: 1, anonymousName: 'NINA'),
        new MemberStub('b@example.com', id: 2, anonymousName: 'Nina (2)'),
    );

    expect(($this->apply)()->get_data())->toBe(['received' => true])
        ->and($this->members->findByEmail('nina@example.com')->getAnonymousName())->toBe('Nina (3)');
});

test('a numbered name still fits', function () {
    $name = str_repeat('é', 100);
    ($this->with)(new MemberStub('a@example.com', id: 1, anonymousName: $name));

    ($this->apply)(['name' => $name]);

    expect($this->members->findByEmail('nina@example.com')->getAnonymousName())
        ->toBe(str_repeat('é', 96) . ' (2)');
});

// ── Somebody already on record ────────────────────────────────────────

test('a member who has not started moves to applied, and nothing else changes', function (bool $responder) {
    ($this->with)(applicant(ResponderCertification::None, $responder));

    $result = ($this->apply)(['name' => 'Somebody Else', 'email' => 'NINA@example.com']);
    $member = $this->members->findById(5);

    expect($result->get_data())->toBe(['received' => true])
        ->and($this->members->count())->toBe(1)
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
        ->and($this->members->count())->toBe(1)
        ->and($this->audit->entries)->toBe([]);
})->with([
    'applied'     => [ResponderCertification::Applied],
    'in training' => [ResponderCertification::InTraining],
    'pending'     => [ResponderCertification::Pending],
    'certified'   => [ResponderCertification::Certified],
]);

// ── Refusals ──────────────────────────────────────────────────────────

test('each mistake is reported against its field, and nothing is saved', function (array $changes, array $fields) {
    $result = ($this->apply)($changes);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_data()['status'])->toBe(422)
        ->and(array_keys($result->get_error_data()['fields']))->toBe($fields)
        ->and($this->members->count())->toBe(0);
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

test('another site cannot post the form', function () {
    $request = new WP_REST_Request([]);
    $request->set_header('Origin', 'https://elsewhere.example');

    expect($this->controller->apply($request)->get_error_data()['status'])->toBe(403);
});

test('too many applications from one address are refused', function () {
    for ($i = 0; $i < 20; $i++) {
        expect(($this->apply)())->not->toBeInstanceOf(WP_Error::class);
    }

    expect(($this->apply)()->get_error_data()['status'])->toBe(429);
});

test('the route is public', function () {
    WpState::$restRoutes = [];
    $this->controller->registerRoutes();

    expect(WpState::$restRoutes)->toHaveCount(1)
        ->and(WpState::$restRoutes[0]['route'])->toBe('/applications')
        ->and(WpState::$restRoutes[0]['args']['methods'])->toBe('POST')
        ->and(WpState::$restRoutes[0]['args']['permission_callback'])->toBe('__return_true');
});

// ── The page ──────────────────────────────────────────────────────────

/** @param array<int, string> $groups */
function renderApplyPage(array $groups, ?Session $session): string
{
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

test('the form leads back to where they came from', function () {
    expect(renderApplyPage([], null))
        ->toContain('/reach/signin"', '<span>Back to sign in</span>')
        ->not->toContain('/reach/home"')
        ->and(renderApplyPage([], $this->sessionFor('mary@example.com')))
        ->toContain('/reach/home"', '<span>Back to menu</span>')
        ->not->toContain('/reach/signin"');
});

test('the form lists the named groups in order', function () {
    $groups = $this->groups->all();
    $html = renderApplyPage($groups, null);

    expect($groups)->toBe([8 => 'bedminster & Ashton', 7 => 'Southville'])
        ->and($html)->toContain(
            'id="reach-apply-name"',
            'id="reach-apply-mobile"',
            'id="reach-apply-email"',
            '<option value="8">bedminster &amp; Ashton</option>',
            '<option value="7">Southville</option>',
        );
});
