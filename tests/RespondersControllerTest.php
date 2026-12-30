<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;
use Reach\Responders\PrivacyInvitationMailer;
use Reach\Responders\PrivacyInvitations;
use Reach\Rest\RespondersController;
use Reach\Session\CurrentSession;
use Reach\Session\SessionCookie;
use Reach\Session\SessionCsrf;
use Reach\Session\SessionRevocationList;
use Reach\Tests\Fixtures\FakeMemberFactory;
use Reach\Tests\Fixtures\FakeMemberRevisor;
use Reach\Tests\Fixtures\FakePrivacyPolicyRepository;
use Reach\Tests\Fixtures\MemberStub;
use Reach\Tests\Fixtures\StoringMemberRepository;
use Scrutiny\Audit\AuditDetail;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;
use WP_Error;
use WP_REST_Request;

/**
 * Tests for {@see RespondersController}.
 *
 * Three people sign in across these tests: a panellist, a certified responder who
 * is not one, and a 12th-stepper. What matters is that only the first can
 * change anything, and that whatever anyone does is audited in their name.
 */

const PANELLIST = 10;
const PLAIN = 11;
const TRAINEE = 12;

/** A responder whose details can be varied by name. */
function responder(int $id, string $name, mixed ...$overrides): MemberStub
{
    return new MemberStub(...($overrides + [
        'personalEmail'      => strtolower($name) . '@example.com',
        'twelfthStepper'     => false,
        'telephoneResponder' => true,
        'id'                 => $id,
        'anonymousName'      => $name,
        'mobileNumber'       => '07700 9000' . $id,
    ]));
}

beforeEach(function () {
    WpState::$mail = [];
    WpState::$mailResult = true;
    $_COOKIE = [];

    $this->members = new StoringMemberRepository([
        responder(
            PANELLIST,
            'Mary',
            responderCertification: ResponderCertification::Certified,
            telephonePanellist: true
        ),
        responder(PLAIN, 'Paul', responderCertification: ResponderCertification::Certified),
        responder(TRAINEE, 'Anna', assignedPanellist: PANELLIST, gdprAccepted: false),
        new MemberStub('stepper@example.com', true, false, 20, anonymousName: 'Stan', mobileNumber: '07700 900020'),
    ]);
    $this->policies = new FakePrivacyPolicyRepository(FakePrivacyPolicyRepository::policy('<p>We keep it safe.</p>'));
    $this->audit = new SpyAuditLogger();

    // A controller with $email signed in, and a request carrying their token.
    $this->as = function (string $email): void {
        $session = $this->sessionFor($email);
        $cookie = new SessionCookie();
        $_COOKIE[SessionCookie::COOKIE_NAME] = $cookie->sign($session);
        $this->token = (new SessionCsrf())->mint($session);
        $this->controller = new RespondersController(
            $this->members,
            new FakeMemberFactory(),
            new FakeMemberRevisor(),
            new PrivacyInvitations(
                $this->members,
                new FakeMemberRevisor(),
                $this->policies,
                new PrivacyInvitationMailer()
            ),
            new CurrentSession($cookie, $this->members, new SessionRevocationList()),
            new SessionCsrf(),
            new RateLimiter(),
            $this->audit,
        );
    };
    $this->request = function (array $params = []): WP_REST_Request {
        $request = new WP_REST_Request($params);
        $request->set_header(SessionCsrf::HEADER, $this->token);

        return $request;
    };
    $this->add = fn (array $changes = []) => $this->controller->create(($this->request)($changes + [
        'name'              => 'Nina',
        'email'             => 'nina@example.com',
        'mobile'            => '07700 900123',
        'landline'          => '',
        'preferred_contact' => 'Mobile',
    ]));

    ($this->as)('mary@example.com');
});

afterEach(function () {
    WpState::$mailResult = true;
    $_COOKIE = [];
});

function errorStatus(mixed $result): ?int
{
    return $result instanceof WP_Error ? ($result->get_error_data()['status'] ?? null) : null;
}

// ── Who may do what ───────────────────────────────────────────────────

test('nobody gets in without signing in', function () {
    $_COOKIE = [];
    $request = ($this->request)();

    expect(errorStatus($this->controller->requireSession($request)))->toBe(401)
        ->and(errorStatus($this->controller->requirePanellist($request)))->toBe(401);
});

test('a request without the session token is refused', function () {
    expect(errorStatus($this->controller->requireSession(new WP_REST_Request())))->toBe(403)
        ->and(errorStatus($this->controller->requirePanellist(new WP_REST_Request())))->toBe(403);
});

test('a panellist passes both checks', function () {
    expect($this->controller->requireSession(($this->request)()))->toBeTrue()
        ->and($this->controller->requirePanellist(($this->request)()))->toBeTrue();
});

test('anyone else may look but not change', function (string $email) {
    ($this->as)($email);

    expect($this->controller->requireSession(($this->request)()))->toBeTrue();

    $refused = $this->controller->requirePanellist(($this->request)());
    expect(errorStatus($refused))->toBe(403)
        ->and($refused->get_error_code())->toBe('reach_not_a_panellist');
})->with([
    'a certified responder' => ['paul@example.com'],
    'a 12th-stepper'        => ['stepper@example.com'],
]);

test('every route that changes a responder is for panellists', function () {
    WpState::$restRoutes = [];
    $this->controller->registerRoutes();

    $checks = [];
    foreach (WpState::$restRoutes as $route) {
        $checks[$route['args']['methods'] . ' ' . $route['route']] = $route['args']['permission_callback'][1];
    }

    expect($checks)->toBe([
        'GET /responders'                               => 'requireSession',
        'POST /responders'                              => 'requirePanellist',
        'GET /responders/contacts/(?P<ids>\d+(?:,\d+)*)' => 'requireSession',
        'POST /responders/(?P<id>\d+)/call'             => 'requireSession',
        'POST /responders/(?P<id>\d+)/certification'    => 'requirePanellist',
        'POST /responders/(?P<id>\d+)/privacy-email'    => 'requirePanellist',
    ]);
});

// ── The list ──────────────────────────────────────────────────────────

test('the list is every telephone responder, in name order', function () {
    $data = $this->controller->index()->get_data();

    expect(array_column($data['responders'], 'name'))->toBe(['Anna', 'Mary', 'Paul'])
        ->and($data['panellist'])->toBeTrue()
        ->and($data['responders'][0])->toBe([
            'id'               => TRAINEE,
            'name'             => 'Anna',
            'number'           => '07700 900012',
            'certification'    => 'None',
            'privacy_accepted' => false,
            'mine'             => true,
            'is_panellist'     => false,
            'twelfth_stepper'  => false,
        ])
        ->and($data['responders'][1]['is_panellist'])->toBeTrue();
});

test('what only panellists need is left out for everyone else', function () {
    ($this->as)('stepper@example.com');

    $data = $this->controller->index()->get_data();

    expect($data['panellist'])->toBeFalse()
        ->and($data['responders'][0])->not->toHaveKeys(['is_panellist', 'twelfth_stepper'])
        ->and(array_column($data['responders'], 'mine'))->toBe([false, false, false]);
});

test('each number shown is audited in the viewer\'s name', function () {
    $this->members = new StoringMemberRepository([
        $this->members->findById(PANELLIST),
        responder(30, 'Lena', landlineNumber: '0117 496 0123', preferredContact: PreferredContact::Landline),
        responder(31, 'Nora', mobileNumber: ''),
        responder(32, 'Olga', mobileNumber: '', landlineNumber: '0117 496 0456'),
    ]);
    ($this->as)('mary@example.com');

    $rows = $this->controller->index()->get_data()['responders'];

    // Nora has no number, so nobody saw one. Olga's only number is used
    // although it is not the one she prefers.
    expect(array_column($rows, 'number', 'name'))->toBe([
        'Lena' => '0117 496 0123',
        'Mary' => '07700 900010',
        'Nora' => '',
        'Olga' => '0117 496 0456',
    ])
        ->and(array_map(
            static fn (array $entry): array => [$entry['action'], $entry['entityId'], $entry['fieldName'], $entry['detail']],
            $this->audit->entries
        ))->toBe([
            ['view', 30, 'landline-number', 'caller:Mary#10'],
            ['view', PANELLIST, 'mobile-number', 'caller:Mary#10'],
            ['view', 32, 'landline-number', 'caller:Mary#10'],
        ]);
});

test('the list cannot be read over and over', function () {
    for ($i = 0; $i < 60; $i++) {
        $this->controller->index();
    }

    expect(errorStatus($this->controller->index()))->toBe(429);
});

// ── Ringing ───────────────────────────────────────────────────────────

test('tapping a number is audited as a call', function () {
    ($this->as)('stepper@example.com');

    $this->controller->call(($this->request)(['id' => PLAIN]));

    expect($this->audit->entries)->toBe([[
        'action'     => 'call',
        'entityType' => 'member',
        'entityId'   => PLAIN,
        'fieldName'  => 'mobile-number',
        'detail'     => 'caller:Stan#20;result:Number tapped',
    ]]);
});

test('only a responder with a number can have been rung', function (int $id) {
    $this->members->save(responder(TRAINEE, 'Anna', mobileNumber: ''));

    expect(errorStatus($this->controller->call(($this->request)(['id' => $id]))))->toBe(404)
        ->and($this->audit->entries)->toBe([]);
})->with(['not a responder' => [20], 'nobody' => [999], 'no number' => [TRAINEE]]);

// ── The rota's numbers ────────────────────────────────────────────────

test('the rota gets a mobile before a landline, and only for responders', function () {
    $this->members = new StoringMemberRepository([
        $this->members->findById(PANELLIST),
        $this->members->findById(20),
        responder(30, 'Lena', landlineNumber: '0117 496 0123', preferredContact: PreferredContact::Landline),
        responder(31, 'Nora', mobileNumber: ''),
        responder(32, 'Olga', mobileNumber: '', landlineNumber: '0117 496 0456'),
    ]);
    ($this->as)('mary@example.com');

    // Stan (20) is not a responder, Nora (31) has no number, 999 is nobody.
    $data = $this->controller->contacts(($this->request)(['ids' => '30,30,20,31,32,999']))->get_data();

    expect($data)->toBe(['contacts' => [
        ['id' => 30, 'number' => '07700 900030', 'can_text' => true],
        ['id' => 32, 'number' => '0117 496 0456', 'can_text' => false],
    ]])
        ->and(array_map(
            static fn (array $entry): array => [$entry['action'], $entry['entityId'], $entry['fieldName'], $entry['detail']],
            $this->audit->entries
        ))->toBe([
            ['view', 30, 'mobile-number', 'caller:Mary#10'],
            ['view', 32, 'landline-number', 'caller:Mary#10'],
        ]);
});

test('the rota\'s numbers cannot be read over and over', function () {
    for ($i = 0; $i < 300; $i++) {
        $this->controller->contacts(($this->request)(['ids' => (string) PLAIN]));
    }

    expect(errorStatus($this->controller->contacts(($this->request)(['ids' => (string) PLAIN]))))->toBe(429);
});

test('a tap on the rota is audited against the number it used', function (string $via, string $action, string $result) {
    $this->members->save(
        responder(TRAINEE, 'Anna', landlineNumber: '0117 496 0123', preferredContact: PreferredContact::Landline)
    );

    $this->controller->call(($this->request)(['id' => TRAINEE, 'via' => $via]));

    expect($this->audit->entries)->toBe([[
        'action'     => $action,
        'entityType' => 'member',
        'entityId'   => TRAINEE,
        'fieldName'  => 'mobile-number',
        'detail'     => 'caller:Mary#10;result:' . $result,
    ]]);
})->with([
    'a call'         => ['rota-call', 'call', 'Number tapped'],
    'a text message' => ['rota-text', 'message', 'Text message tapped'],
]);

test('a landline cannot have been sent a text message', function () {
    $this->members->save(responder(TRAINEE, 'Anna', mobileNumber: '', landlineNumber: '0117 496 0123'));

    expect(errorStatus($this->controller->call(($this->request)(['id' => TRAINEE, 'via' => 'rota-text']))))->toBe(404)
        ->and($this->audit->entries)->toBe([]);
});

// ── Adding ────────────────────────────────────────────────────────────

test('a new responder is uncertified, and assigned to whoever added them', function () {
    $response = ($this->add)(['landline' => '0117 496 0123', 'preferred_contact' => 'Landline']);

    $member = $this->members->findByEmail('nina@example.com');

    expect($response->get_status())->toBe(201)
        ->and($response->get_data())->toBe(['id' => $member->getId(), 'name' => 'Nina', 'email' => 'sent'])
        ->and($member->isTelephoneResponder())->toBeTrue()
        ->and($member->getResponderCertification())->toBe(ResponderCertification::None)
        ->and($member->getAssignedPanellist())->toBe(PANELLIST)
        ->and($member->isGdprAccepted())->toBeFalse()
        ->and($member->isTwelfthStepper())->toBeFalse()
        ->and($member->getMobileNumber())->toBe('07700 900123')
        ->and($member->getPreferredContact())->toBe(PreferredContact::Landline);
});

test('adding and emailing a responder are both audited', function () {
    $id = ($this->add)()->get_data()['id'];

    expect(array_map(
        static fn (array $entry): array => [$entry['action'], $entry['entityId'], $entry['fieldName'], $entry['detail']],
        $this->audit->entries
    ))->toBe([
        ['create', $id, 'all-fields', 'caller:Mary#10;result:Added as a telephone responder'],
        ['message', $id, 'personal-email', 'caller:Mary#10;result:Privacy policy emailed'],
    ]);
});

test('the panellist is told when no email went out', function (string $expected, callable $arrange) {
    $arrange($this);

    $response = ($this->add)();

    expect($response->get_data()['email'])->toBe($expected)
        ->and($this->members->findByEmail('nina@example.com'))->not->toBeNull()
        ->and($this->audit->actions())->toBe(['create']);
})->with([
    'no active policy' => ['no_policy', function ($test) {
        $test->policies->active = null;
    }],
    'mail refused'     => ['failed', function () {
        WpState::$mailResult = false;
    }],
]);

test('bad details are refused, field by field', function () {
    $result = ($this->add)(['name' => ' ', 'email' => 'nope', 'mobile' => '123', 'preferred_contact' => 'Landline']);

    expect(errorStatus($result))->toBe(422)
        ->and(array_keys($result->get_error_data()['fields']))->toBe(['name', 'email', 'mobile', 'landline'])
        ->and($this->audit->entries)->toBe([])
        ->and(WpState::$mail)->toBe([]);
});

test('an email address already on record is refused, in any case', function () {
    $result = ($this->add)(['email' => 'Stepper@Example.com']);

    expect(errorStatus($result))->toBe(422)
        ->and($result->get_error_data()['fields'])->toHaveKey('email')
        ->and($this->members->count())->toBe(4);
});

test('an anonymous name already in use is refused, in any case', function () {
    $result = ($this->add)(['name' => 'stan']);

    expect(errorStatus($result))->toBe(422)
        ->and($result->get_error_data()['fields'])->toHaveKey('name')
        ->and($this->members->count())->toBe(4);
});

test('a failed save is reported and not audited', function () {
    $this->members->writesFail = true;

    expect(errorStatus(($this->add)()))->toBe(500)
        ->and($this->audit->entries)->toBe([])
        ->and(WpState::$mail)->toBe([]);
});

test('responders cannot be added without limit', function () {
    for ($i = 0; $i < 20; $i++) {
        ($this->add)(['name' => "Nina $i", 'email' => "nina$i@example.com"]);
    }

    expect(errorStatus(($this->add)()))->toBe(429);
});

// ── Certification ─────────────────────────────────────────────────────

test('a panellist changes a certification, and it is audited', function () {
    $result = $this->controller->certify(($this->request)(['id' => TRAINEE, 'certification' => 'In Training']));

    expect($result->get_data())->toBe(['certification' => 'In Training'])
        ->and($this->members->findById(TRAINEE)->getResponderCertification())->toBe(ResponderCertification::InTraining)
        ->and($this->audit->entries)->toBe([[
            'action'     => 'update',
            'entityType' => 'member',
            'entityId'   => TRAINEE,
            'fieldName'  => 'responder-certification',
            'detail'     => 'caller:Mary#10;result:None to In Training',
        ]]);
});

test('a panellist who is not a responder can change one too', function () {
    $this->members->save(new MemberStub(
        'pat@example.com',
        false,
        false,
        20,
        anonymousName: 'Pat',
        telephonePanellist: true
    ));
    ($this->as)('pat@example.com');

    $request = ($this->request)(['id' => TRAINEE, 'certification' => 'Pending']);
    expect($this->controller->requirePanellist($request))->toBeTrue()
        ->and($this->controller->certify($request)->get_data())->toBe(['certification' => 'Pending']);
});

test('a panellist cannot put anybody back to None or Applied', function (string $level) {
    $result = $this->controller->certify(($this->request)(['id' => PLAIN, 'certification' => $level]));

    expect(errorStatus($result))->toBe(400)
        ->and($this->members->findById(PLAIN)->getResponderCertification())->toBe(ResponderCertification::Certified);
})->with(['None', 'Applied']);

test('somebody certified cannot go back to In Training', function () {
    $result = $this->controller->certify(($this->request)(['id' => PLAIN, 'certification' => 'In Training']));

    expect(errorStatus($result))->toBe(409)
        ->and($result->get_error_code())->toBe('reach_already_certified')
        ->and($this->members->findById(PLAIN)->getResponderCertification())->toBe(ResponderCertification::Certified)
        ->and($this->audit->entries)->toBe([]);
});

test('suspending somebody who is signed in shuts them out at their next request', function (int $id, string $email) {
    ($this->as)($email);
    expect($this->controller->requireSession(($this->request)()))->toBeTrue();

    ($this->as)('mary@example.com');
    $result = $this->controller->certify(($this->request)(['id' => $id, 'certification' => 'Suspended']));
    expect($result->get_data())->toBe(['certification' => 'Suspended']);

    ($this->as)($email);
    expect(errorStatus($this->controller->requireSession(($this->request)())))->toBe(401);
})->with([
    'a certified responder' => [PLAIN, 'paul@example.com'],
    'a panellist'           => [PANELLIST, 'mary@example.com'],
]);

test('nobody is certified before accepting the privacy policy', function () {
    $certify = fn () => $this->controller->certify(($this->request)(['id' => TRAINEE, 'certification' => 'Certified']));

    $refused = $certify();
    expect(errorStatus($refused))->toBe(409)
        ->and($refused->get_error_code())->toBe('reach_privacy_not_accepted')
        ->and($this->audit->entries)->toBe([]);

    $this->members->save(responder(TRAINEE, 'Anna', assignedPanellist: PANELLIST));
    expect($certify()->get_data())->toBe(['certification' => 'Certified']);
});

test('somebody already certified is left alone, accepted or not', function () {
    $this->members->save(responder(
        PLAIN,
        'Paul',
        responderCertification: ResponderCertification::Certified,
        gdprAccepted: false
    ));

    $result = $this->controller->certify(($this->request)(['id' => PLAIN, 'certification' => 'Certified']));

    expect($result->get_data())->toBe(['certification' => 'Certified'])
        ->and($this->audit->entries)->toBe([]);
});

test('a panellist who ends their own certification is still one, and still signed in', function () {
    $this->controller->certify(($this->request)(['id' => PANELLIST, 'certification' => 'Pending']));
    expect($this->members->findById(PANELLIST)->isTelephonePanellist())->toBeTrue();

    ($this->as)('mary@example.com');
    expect($this->controller->requirePanellist(($this->request)()))->toBeTrue();
});

test('a change that did not stick is reported and not audited', function (string $fault) {
    $this->members->{$fault} = true;

    $result = $this->controller->certify(($this->request)(['id' => TRAINEE, 'certification' => 'Pending']));

    expect(errorStatus($result))->toBe(500)
        ->and($this->audit->entries)->toBe([]);
})->with(['refused' => ['writesFail'], 'put back by another plugin' => ['writesAreIgnored']]);

test('only a responder can be certified, and only to a real level', function (array $params, int $status) {
    expect(errorStatus($this->controller->certify(($this->request)($params))))->toBe($status);
})->with([
    'not a responder' => [['id' => 20, 'certification' => 'Pending'], 404],
    'no such level'   => [['id' => TRAINEE, 'certification' => 'Expert'], 400],
]);

// ── Sending the policy again ──────────────────────────────────────────

test('a panellist can send the privacy email again', function () {
    $result = $this->controller->sendPrivacyEmail(($this->request)(['id' => TRAINEE]));

    expect($result->get_data())->toBe(['email' => 'sent'])
        ->and(WpState::$mail[0]['to'])->toBe('anna@example.com')
        ->and($this->audit->actions())->toBe(['message']);
});

test('there is nobody to send it to', function (int $id, int $status) {
    $this->members->save(responder(TRAINEE, 'Anna', personalEmail: '', gdprAccepted: false));

    expect(errorStatus($this->controller->sendPrivacyEmail(($this->request)(['id' => $id]))))->toBe($status)
        ->and(WpState::$mail)->toBe([]);
})->with(['already accepted' => [PLAIN, 409], 'no address' => [TRAINEE, 409], 'not a responder' => [20, 404]]);

test('nobody is sent it more than three times an hour', function () {
    $send = fn () => $this->controller->sendPrivacyEmail(($this->request)(['id' => TRAINEE]));
    $send();
    $send();
    $send();

    expect(errorStatus($send()))->toBe(429)
        ->and(WpState::$mail)->toHaveCount(3);
});

// ── The audit log's side of it ────────────────────────────────────────

test('Scrutiny can read every detail written here', function () {
    $this->controller->index();
    $this->controller->call(($this->request)(['id' => PLAIN]));
    ($this->add)();
    $this->controller->certify(($this->request)(['id' => TRAINEE, 'certification' => 'Applied']));

    foreach ($this->audit->entries as $entry) {
        expect(AuditDetail::parseCallerDetail($entry['detail']))->not->toBeNull()
            ->and(AuditDetail::parseCallerDetail($entry['detail'])[1])->toBe(PANELLIST);
    }
});
