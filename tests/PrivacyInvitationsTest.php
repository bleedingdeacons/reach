<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;
use Reach\Responders\InvitationResult;
use Reach\Responders\PrivacyInvitationMailer;
use Reach\Responders\PrivacyInvitations;
use Reach\Rest\PrivacyAcceptanceController;
use Reach\Tests\Fixtures\FakeMemberRevisor;
use Reach\Tests\Fixtures\FakePrivacyPolicyRepository;
use Reach\Tests\Fixtures\MemberStub;
use Reach\Tests\Fixtures\StoringMemberRepository;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use WP_Error;
use WP_REST_Request;

/**
 * From the privacy policy being emailed to its being accepted:
 * {@see PrivacyInvitations}, its mailer, the endpoint behind the "I accept"
 * button, and the page the button is on.
 */

beforeEach(function () {
    WpState::$mail = [];
    WpState::$mailResult = true;

    $this->anna = new MemberStub(
        'anna@example.com',
        false,
        true,
        12,
        anonymousName: 'Anna',
        mobileNumber: '07700 900012',
        gdprAccepted: false
    );
    $this->mary = new MemberStub('mary@example.com', id: 10, anonymousName: 'Mary');
    $this->members = new StoringMemberRepository([$this->anna, $this->mary]);
    $this->policies = new FakePrivacyPolicyRepository(FakePrivacyPolicyRepository::policy(
        '<h2>Your data</h2><p>We keep it safe &amp; sound.<br>Always.</p><ul><li>Names</li><li>Numbers</li></ul>'
        . '<p>See <a href="https://example.org/rights">your rights</a>.</p>'
    ));
    $this->invitations = new PrivacyInvitations(
        $this->members,
        new FakeMemberRevisor(),
        $this->policies,
        new PrivacyInvitationMailer()
    );
    $this->audit = new SpyAuditLogger();
    $this->controller = new PrivacyAcceptanceController($this->invitations, new RateLimiter(), $this->audit);

    // Email Anna, and take the token out of the link as she would.
    $this->emailAnna = function (): string {
        $this->invitations->send($this->anna, $this->mary, true);
        preg_match('/token=([0-9a-f]+)/', (string) end(WpState::$mail)['message'], $matches);

        return $matches[1];
    };
    $this->accept = fn (string $token, ?string $policy = null) => $this->controller->accept(new WP_REST_Request([
        'token'  => $token,
        'policy' => $policy ?? PrivacyInvitations::fingerprint($this->policies->active),
    ]));
});

afterEach(function () {
    WpState::$mailResult = true;
    $_GET = [];
});

// ── The email ─────────────────────────────────────────────────────────

test('the email says who added them, what is held, and the policy', function () {
    ($this->emailAnna)();

    $mail = WpState::$mail[0];
    expect($mail['to'])->toBe('anna@example.com')
        ->and($mail['message'])->toContain(
            'Hello Anna,',
            'Mary has added you as a telephone responder',
            '- Email address: anna@example.com',
            '- Mobile number: 07700 900012',
            '- Landline number: none',
            '/reach/privacy',
            'Privacy policy, version 3',
            "Your data\n\nWe keep it safe & sound.\nAlways.\n\n- Names",
            '- Numbers',
            'See your rights (https://example.org/rights).'
        )
        ->and($mail['message'])->not->toContain('<');
});

test('sent again, the email does not say they have just been added', function () {
    $this->invitations->send($this->anna, $this->mary, false);

    expect(WpState::$mail[0]['message'])
        ->toContain('Mary asked us to send you this')
        ->not->toContain('has added you');
});

test('only a hash of the token is kept', function () {
    $token = ($this->emailAnna)();

    expect($token)->toHaveLength(64)
        ->and($this->anna->getUnityExtendedValue(PrivacyInvitations::TOKEN_KEY))->toBe(hash('sha256', $token));
});

test('nothing is sent without an active policy', function (?string $text) {
    $this->policies->active = $text !== null ? FakePrivacyPolicyRepository::policy($text) : null;

    expect($this->invitations->send($this->anna, $this->mary, true))->toBe(InvitationResult::NoPolicy)
        ->and(WpState::$mail)->toBe([])
        ->and($this->anna->allUnityExtendedValues())->toBe([]);
})->with(['none' => [null], 'a blank one' => ['  ']]);

test('an email that could not be sent leaves no link behind', function () {
    WpState::$mailResult = false;

    expect($this->invitations->send($this->anna, $this->mary, true))->toBe(InvitationResult::Failed)
        ->and($this->anna->allUnityExtendedValues())->toBe([]);
});

// ── The link ──────────────────────────────────────────────────────────

test('a link finds its member until it expires', function () {
    $token = ($this->emailAnna)();
    expect($this->invitations->memberFor($token)?->getId())->toBe(12);

    $this->anna->setUnityExtendedValue(PrivacyInvitations::EXPIRES_KEY, (string) (time() - 1));
    expect($this->invitations->memberFor($token))->toBeNull();
});

test('a new email replaces the old link', function () {
    $old = ($this->emailAnna)();
    $new = ($this->emailAnna)();

    expect($this->invitations->memberFor($old))->toBeNull()
        ->and($this->invitations->memberFor($new))->not->toBeNull();
});

test('a made-up link finds nobody', function (string $token) {
    ($this->emailAnna)();

    expect($this->invitations->memberFor($token))->toBeNull();
})->with(['', 'abc', str_repeat('a', 64), str_repeat('A', 64)]);

// ── Accepting ─────────────────────────────────────────────────────────

test('accepting records what was accepted, when and how', function () {
    $before = gmdate('Y-m-d H:i:s');
    $result = ($this->accept)(($this->emailAnna)());

    $anna = $this->members->findById(12);
    expect($result->get_data())->toBe(['accepted' => true])
        ->and($anna->isGdprAccepted())->toBeTrue()
        ->and($anna->getGdprAcceptedAt())->toMatch('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/')
        ->and($anna->getGdprAcceptedAt() >= $before)->toBeTrue()
        ->and($anna->getGdprAcceptanceVersion())->toBe('3')
        ->and($anna->getGdprAcceptanceMethod())->toBe('email')
        ->and($anna->getGdprAcceptanceStatement())->toBe($this->policies->active->getPolicy())
        ->and($this->audit->entries)->toBe([[
            'action'     => 'update',
            'entityType' => 'member',
            'entityId'   => 12,
            'fieldName'  => 'gdpr-accepted',
            'detail'     => 'caller:Anna#12;result:Accepted privacy policy version 3 from an emailed link',
        ]]);
});

test('a link works once', function () {
    $token = ($this->emailAnna)();
    ($this->accept)($token);

    $again = ($this->accept)($token);

    expect($again)->toBeInstanceOf(WP_Error::class)
        ->and($again->get_error_code())->toBe('reach_invalid_privacy_link')
        ->and($this->audit->entries)->toHaveCount(1);
});

test('a policy that changed under them is not recorded as accepted', function (callable $change) {
    $token = ($this->emailAnna)();
    $seen = PrivacyInvitations::fingerprint($this->policies->active);
    $change($this->policies);

    $result = ($this->accept)($token, $seen);

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_code())->toBe('reach_policy_changed')
        ->and($this->members->findById(12)->isGdprAccepted())->toBeFalse()
        ->and($this->invitations->memberFor($token))->not->toBeNull('the link must survive a reload');
})->with([
    'edited in place' => [function ($policies) {
        $policies->active = FakePrivacyPolicyRepository::policy('<p>Different.</p>');
    }],
    'withdrawn'       => [function ($policies) {
        $policies->active = null;
    }],
]);

test('a failed save leaves the link working and is not audited', function () {
    $token = ($this->emailAnna)();
    $this->members->writesFail = true;

    expect(($this->accept)($token))->toBeInstanceOf(WP_Error::class)
        ->and($this->invitations->memberFor($token))->not->toBeNull()
        ->and($this->audit->entries)->toBe([]);
});

test('guessing at links is limited', function () {
    for ($i = 0; $i < 20; $i++) {
        ($this->accept)(str_repeat('b', 64));
    }

    expect(($this->accept)(($this->emailAnna)())->get_error_code())->toBe('reach_rate_limited');
});

// ── The page ──────────────────────────────────────────────────────────

function renderPrivacyPage(PrivacyInvitations $invitations, string $token): string
{
    defined('REACH_PLUGIN_URL') || define('REACH_PLUGIN_URL', 'https://example.test/wp-content/plugins/reach/');
    defined('REACH_VERSION') || define('REACH_VERSION', '0.0.0-test');

    $_GET = ['token' => $token];
    ob_start();
    try {
        require dirname(__DIR__) . '/templates/privacy.php';
    } finally {
        $html = (string) ob_get_clean();
    }

    return $html;
}

test('opening the page shows the policy and changes nothing', function () {
    $token = ($this->emailAnna)();

    $html = renderPrivacyPage($this->invitations, $token);

    expect($html)->toContain('<h2>Your data</h2>', 'I accept', 'content="no-referrer"')
        ->not->toContain('Anna')
        ->not->toContain($token)
        ->and($this->members->findById(12)->isGdprAccepted())->toBeFalse()
        ->and($this->invitations->memberFor($token))->not->toBeNull();
});

test('the page offers no button without a working link and a policy', function (bool $goodLink, string $says) {
    $token = ($this->emailAnna)();
    if ($goodLink) {
        $this->policies->active = null;
    }

    $html = renderPrivacyPage($this->invitations, $goodLink ? $token : '"><script>x</script>');

    expect($html)->toContain($says)
        ->not->toContain('I accept')
        ->not->toContain('<script>x');
})->with([
    'bad link'  => [false, 'This link has been used or has expired'],
    'no policy' => [true, 'There is no policy to show'],
]);
