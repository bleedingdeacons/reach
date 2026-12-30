<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Auth\OutreachEligibility;
use Reach\CallAttempts\AttemptTokenMinter;
use Reach\CallAttempts\CallAttempt;
use Reach\CallAttempts\CallAttemptRepository;
use Reach\CallAttempts\ResponsivenessScorer;
use Reach\Core\RateLimiter;
use Reach\Frontend\PageRouter;
use Reach\Geocoding\Coordinates;
use Reach\Resolution\NearestMembersResolver;
use Reach\Responders\PrivacyInvitationMailer;
use Reach\Responders\PrivacyInvitations;
use Reach\Rest\CallAttemptController;
use Reach\Rest\NearestMembersController;
use Reach\Rest\RespondersController;
use Reach\Rest\TrainingRotaController;
use Reach\Session\CurrentSession;
use Reach\Session\Session;
use Reach\Session\SessionCsrf;
use Reach\Tests\Fixtures\FakeMemberFactory;
use Reach\Tests\Fixtures\FakeMemberRevisor;
use Reach\Tests\Fixtures\FakePrivacyPolicyRepository;
use Reach\Tests\Fixtures\MemberStub;
use Reach\Tests\Fixtures\StubGeocoder;
use Reach\Training\TrainingBookings;
use Reach\Training\TrainingDirectory;
use Reach\Training\TrainingGeocoder;
use Reach\Training\TrainingMode;
use Reach\Training\TrainingRota;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Unity\Members\Interfaces\Member;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

use function Brain\Monkey\Functions\when;

/**
 * Tests for training: who signs in to it, and that every endpoint a
 * trainee reaches serves them made-up data and leaves nothing real behind —
 * no audit rows, no call attempts, nothing on Trusted's rota.
 */

const TRAINEE_EMAIL = 'tara@example.com';

function trainingResponder(ResponderCertification $certification, mixed ...$overrides): MemberStub
{
    return new MemberStub(...($overrides + [
        'personalEmail'          => TRAINEE_EMAIL,
        'twelfthStepper'         => false,
        'telephoneResponder'     => true,
        'id'                     => 30,
        'responderCertification' => $certification,
        'anonymousName'          => 'Tara',
        'mobileNumber'           => '07700 900999',
    ]));
}

function trainingFor(): TrainingMode
{
    $directory = new TrainingDirectory();

    return new TrainingMode(
        $directory,
        new NearestMembersResolver($directory, new TrainingGeocoder(
            new StubGeocoder(['BS1' => new Coordinates(51.45324558706459, -2.593828108208961)]),
            TrainingDirectory::places(),
        )),
        new TrainingRota($directory, new TrainingBookings()),
    );
}

/** A repository of call attempts that fails the test if it is touched. */
function untouchedCallAttempts(): CallAttemptRepository
{
    return new class implements CallAttemptRepository {
        public function record(int $memberId, string $viewerEmail, string $viewerProvider, string $outcome, ?string $note, int $now): CallAttempt
        {
            throw new \LogicException('A trainee recorded a call attempt');
        }

        public function forMembersSince(array $memberIds, int $sinceSeconds, int $now): array
        {
            throw new \LogicException('A trainee read call attempts');
        }

        public function list(array $filters, int $limit, int $offset): array
        {
            return [];
        }

        public function countWhere(array $filters): int
        {
            return 0;
        }

        public function findById(int $id): ?CallAttempt
        {
            return null;
        }
    };
}

function trainingStatus(mixed $result): ?int
{
    return $result instanceof WP_Error ? ($result->get_error_data()['status'] ?? null) : null;
}

beforeEach(function () {
    WpState::$transients = [];
    $_COOKIE = [];
    $this->audit = new SpyAuditLogger();
    $this->session = $this->sessionFor(TRAINEE_EMAIL);
    // Signed in as $member, who is the only member Unity knows.
    $this->signIn = fn (?Member $member): CurrentSession => $this->currentSessionWith($this->session, $member);
    $this->signedRequest = fn (array $params = []): WP_REST_Request => $this->withSessionToken(new WP_REST_Request($params), $this->session);
});

afterEach(function () {
    $_COOKIE = [];
});

// ── Who trains ────────────────────────────────────────────────────────

test('a responder in training signs in to train, and only to train', function () {
    $trainee = trainingResponder(ResponderCertification::InTraining);

    expect(OutreachEligibility::trains($trainee))->toBeTrue()
        ->and(OutreachEligibility::admits($trainee))->toBeTrue()
        ->and(OutreachEligibility::permits($trainee))->toBeFalse();
});

test('nobody else trains', function (MemberStub $member, bool $admitted) {
    expect(OutreachEligibility::trains($member))->toBeFalse()
        ->and(OutreachEligibility::admits($member))->toBe($admitted);
})->with([
    // Let in to the real thing by their other role, as before.
    'in training, and a 12th stepper' => [trainingResponder(ResponderCertification::InTraining, twelfthStepper: true), true],
    'in training, and a panellist'    => [trainingResponder(ResponderCertification::InTraining, telephonePanellist: true), true],
    'certified'                       => [trainingResponder(ResponderCertification::Certified), true],
    'applied'                         => [trainingResponder(ResponderCertification::Applied), false],
    'pending'                         => [trainingResponder(ResponderCertification::Pending), false],
    'suspended'                       => [trainingResponder(ResponderCertification::Suspended), false],
    // The stage outlasts the role; the role is what training is for.
    'in training, no longer a responder' => [trainingResponder(ResponderCertification::InTraining, telephoneResponder: false), false],
]);

test('a trainee session is a training session and nothing more', function () {
    $current = ($this->signIn)(trainingResponder(ResponderCertification::InTraining));

    expect($current->get())->toBeNull()
        ->and($current->member())->toBeNull()
        ->and($current->isAuthenticated())->toBeFalse()
        ->and($current->training()?->id)->toBe($this->session->id)
        ->and($current->trainee()?->getId())->toBe(30)
        ->and($current->isTraining())->toBeTrue()
        ->and($current->any()?->id)->toBe($this->session->id)
        ->and($current->isSuspended())->toBeFalse();
});

test('a certified responder is not training, and a pending one is not signed in', function () {
    $certified = ($this->signIn)(trainingResponder(ResponderCertification::Certified));
    $pending = ($this->signIn)(trainingResponder(ResponderCertification::Pending));

    expect($certified->training())->toBeNull()
        ->and($certified->trainee())->toBeNull()
        ->and($certified->any()?->id)->toBe($this->session->id)
        ->and($pending->any())->toBeNull()
        ->and($pending->isTraining())->toBeFalse();
});

// ── Pages ─────────────────────────────────────────────────────────────

test('a trainee is served the training pages, and the menu for the rest', function (string $page, string $served) {
    expect(PageRouter::templateFor($page, false, false, true))->toBe(REACH_PLUGIN_DIR . 'templates/' . $served . '.php');
})->with([
    ['home', 'home'],
    ['find', 'find'],
    ['shifts', 'shifts'],
    ['responders', 'responders'],
    ['lookup', 'home'],
    ['request', 'home'],
    ['new-responder', 'home'],
    // Public pages are as they are for anybody.
    ['signin', 'signin'],
    ['apply', 'apply'],
]);

test('a trainee is asked to accept the privacy policy before any training page', function (string $page) {
    expect(PageRouter::templateFor($page, false, true, true))->toBe(REACH_PLUGIN_DIR . 'templates/accept-privacy.php');
})->with(['home', 'find', 'shifts', 'responders', 'lookup']);

test('a public page does not wait for a trainee to accept', function () {
    expect(PageRouter::templateFor('apply', false, true, true))->toBe(REACH_PLUGIN_DIR . 'templates/apply.php');
});

// ── Search ────────────────────────────────────────────────────────────

function trainingSearchController(CurrentSession $session, SpyAuditLogger $audit, ?TrainingMode $training): NearestMembersController
{
    $real = new InMemoryMemberRepository([new MemberStub('real@example.com', true, false, 7, area: 'BS1', mobileNumber: '07700 900777')]);

    return new NearestMembersController(
        new NearestMembersResolver($real, new StubGeocoder(['BS1' => new Coordinates(51.45, -2.59)])),
        $audit,
        $session,
        untouchedCallAttempts(),
        new ResponsivenessScorer(),
        new AttemptTokenMinter(),
        new RateLimiter(),
        new SessionCsrf(),
        $training,
    );
}

test('a trainee searches the training directory, and nothing is audited', function () {
    $controller = trainingSearchController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit, trainingFor());

    $response = $controller->getNearest(new WP_REST_Request(['location' => 'BS1', 'accepts' => [], 'limit' => 50, 'max_km' => 10]));

    expect($controller->permissionCallback())->toBeTrue()
        ->and($response)->toBeInstanceOf(WP_REST_Response::class);
    $members = $response->get_data()['members'];
    $directory = new TrainingDirectory();
    // Everybody but the three further than 10 km.
    $steppers = array_filter($directory->findAll(), static fn (Member $m): bool => $m->isTwelfthStepper());
    expect($members)->toHaveCount(count($steppers) - 3);
    foreach ($members as $m) {
        expect($m['id'])->toBeGreaterThanOrEqual(TrainingDirectory::FIRST_ID)
            ->and($m['distance_km'])->toBeLessThanOrEqual(10.0)
            ->and($m['responsiveness'])->toBe($directory->badgeFor($m['id']))
            ->and((new AttemptTokenMinter())->verify($m['attempt_token'], TRAINEE_EMAIL, $m['id'], time()))->toBeTrue();
    }
    expect($this->audit->entries)->toBe([])->and($this->audit->batches)->toBe([]);
});

test('a gender filter keeps everybody near, preferred first', function () {
    $controller = trainingSearchController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit, trainingFor());

    $members = $controller->getNearest(new WP_REST_Request([
        'location' => 'BS1', 'accepts' => ['accepts-non-binary'], 'limit' => 50, 'max_km' => 1,
    ]))->get_data()['members'];

    expect(array_column($members, 'preferred'))->toContain(true, false);
    foreach ($members as $m) {
        expect($m['preferred'])->toBe(in_array('accepts-non-binary', $m['accepts'], true));
    }
});

test('a signed-in responder searches the real members, training or not', function () {
    $controller = trainingSearchController(
        ($this->signIn)(trainingResponder(ResponderCertification::Certified, twelfthStepper: true, area: 'BS1')),
        $this->audit,
        trainingFor(),
    );

    expect(fn () => $controller->getNearest(new WP_REST_Request(['location' => 'BS1', 'accepts' => [], 'limit' => 50])))
        ->toThrow(\LogicException::class, 'read call attempts');
});

test('without training to offer, a trainee is refused as before', function () {
    $controller = trainingSearchController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit, null);

    expect(trainingStatus($controller->permissionCallback()))->toBe(401);
});

test('the session endpoint says who is training', function () {
    $trainee = trainingSearchController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit, trainingFor());
    $certified = trainingSearchController(($this->signIn)(trainingResponder(ResponderCertification::Certified)), $this->audit, trainingFor());

    expect($trainee->getSession(new WP_REST_Request())->get_data())->toMatchArray(['authenticated' => true, 'training' => true])
        ->and($certified->getSession(new WP_REST_Request())->get_data())->toMatchArray(['authenticated' => true, 'training' => false]);
});

// ── Call outcomes ─────────────────────────────────────────────────────

test('a trainee can press the outcome buttons, and nothing is recorded', function () {
    $controller = new CallAttemptController(
        untouchedCallAttempts(),
        new AttemptTokenMinter(),
        ($this->signIn)(trainingResponder(ResponderCertification::InTraining)),
        $this->audit,
        new SessionCsrf(),
        trainingFor(),
    );
    $member = TrainingDirectory::FIRST_ID;

    $result = $controller->create(($this->signedRequest)([
        'member_id'     => $member,
        'outcome'       => CallAttempt::OUTCOME_REACHED,
        'attempt_token' => (new AttemptTokenMinter())->mint(TRAINEE_EMAIL, $member, time()),
    ]));

    expect($controller->permissionCallback())->toBeTrue()
        ->and($result->get_data())->toMatchArray(['recorded' => true, 'training' => true, 'outcome' => 'reached'])
        ->and($this->audit->batches)->toBe([]);
});

test('a trainee still needs the session token and a token for the member', function () {
    $controller = new CallAttemptController(
        untouchedCallAttempts(),
        new AttemptTokenMinter(),
        ($this->signIn)(trainingResponder(ResponderCertification::InTraining)),
        $this->audit,
        new SessionCsrf(),
        trainingFor(),
    );
    $params = ['member_id' => 7, 'outcome' => 'reached', 'attempt_token' => 'nope'];

    expect(trainingStatus($controller->create(new WP_REST_Request($params))))->toBe(403)
        ->and(trainingStatus($controller->create(($this->signedRequest)($params))))->toBe(403);
});

// ── Responders ────────────────────────────────────────────────────────

function trainingRespondersController(CurrentSession $session, SpyAuditLogger $audit): RespondersController
{
    $real = new InMemoryMemberRepository([trainingResponder(ResponderCertification::Certified, id: 7, personalEmail: 'real@example.com')]);

    return new RespondersController(
        $real,
        new FakeMemberFactory(),
        new FakeMemberRevisor(),
        new PrivacyInvitations($real, new FakeMemberRevisor(), new FakePrivacyPolicyRepository(null), new PrivacyInvitationMailer()),
        $session,
        new SessionCsrf(),
        new RateLimiter(),
        $audit,
        trainingFor(),
    );
}

test('a trainee is shown the training responders, with numbers, and nothing is audited', function () {
    $controller = trainingRespondersController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit);

    $data = $controller->index()->get_data();
    $names = array_column($data['responders'], 'name');

    expect($controller->requireSession(($this->signedRequest)()))->toBeTrue()
        ->and($data['panellist'])->toBeFalse()
        ->and($data['responders'])->toHaveCount(count((new TrainingDirectory())->findTelephoneResponders()))
        ->and($names)->not->toContain('Tara')
        ->and(array_unique($names))->toHaveCount(count($names))
        ->and(array_column($data['responders'], 'number'))->each->toMatch('/^(07700 900|0117 496 0)\d{3}$/')
        ->and($this->audit->entries)->toBe([]);
});

test('a trainee gets training numbers for the rota, never a real one', function () {
    $controller = trainingRespondersController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit);
    $responder = (new TrainingDirectory())->rotaResponders()[0];

    $contacts = $controller->contacts(($this->signedRequest)(['ids' => $responder->getId() . ',7']))->get_data()['contacts'];
    $call = $controller->call(($this->signedRequest)(['id' => $responder->getId(), 'via' => 'rota-call']));

    expect($contacts)->toBe([['id' => $responder->getId(), 'number' => $responder->getMobileNumber(), 'can_text' => true]])
        ->and($call->get_data())->toBe(['recorded' => true])
        ->and(trainingStatus($controller->call(($this->signedRequest)(['id' => 7, 'via' => '']))))->toBe(404)
        ->and($this->audit->entries)->toBe([]);
});

test('a trainee cannot do what a panellist does', function () {
    $controller = trainingRespondersController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)), $this->audit);

    expect(trainingStatus($controller->requirePanellist(($this->signedRequest)())))->toBe(403);
});

// ── The training rota ─────────────────────────────────────────────────

function trainingRotaController(CurrentSession $session): TrainingRotaController
{
    when('current_datetime')->justReturn(new \DateTimeImmutable('2026-12-20 09:00'));

    return new TrainingRotaController(trainingFor(), $session, new SessionCsrf(), new RateLimiter());
}

test('only a trainee reaches the training rota', function () {
    $signedOut = trainingRotaController($this->currentSessionSignedOut());
    $certified = trainingRotaController(($this->signIn)(trainingResponder(ResponderCertification::Certified)));

    expect(trainingStatus($signedOut->canRead()))->toBe(401)
        ->and(trainingStatus($certified->canRead()))->toBe(403)
        ->and(trainingStatus($certified->canWrite(($this->signedRequest)())))->toBe(403);
});

test('a trainee books and unbooks a training shift, with the session token', function () {
    $controller = trainingRotaController(($this->signIn)(trainingResponder(ResponderCertification::InTraining)));
    $shifts = $controller->shifts(new WP_REST_Request(['date' => '2026-12-21']))->get_data();
    $open = array_values(array_filter($shifts, static fn (array $s): bool => $s['is_open']))[0]['id'];

    expect($controller->canRead())->toBeTrue()
        ->and(trainingStatus($controller->canWrite(new WP_REST_Request())))->toBe(403)
        ->and($controller->canWrite(($this->signedRequest)()))->toBeTrue();

    $booked = $controller->book(($this->signedRequest)(['rota_ids' => [$open]]));
    expect($booked->get_status())->toBe(201)
        ->and($booked->get_data()['assigned'])->toHaveCount(1);

    $mine = array_column($controller->shifts(new WP_REST_Request(['date' => '2026-12-21']))->get_data(), null, 'id')[$open];
    expect($mine)->toMatchArray(['is_mine' => true, 'assignee' => 'Tara']);

    $removed = $controller->unbook(($this->signedRequest)(['rota' => $open]));
    expect($removed->get_data())->toBe(['removed' => true, 'rota_id' => $open])
        ->and(trainingStatus($controller->unbook(($this->signedRequest)(['rota' => $open]))))->toBe(404)
        ->and(trainingStatus($controller->book(($this->signedRequest)(['rota_ids' => []]))))->toBe(400);
});
