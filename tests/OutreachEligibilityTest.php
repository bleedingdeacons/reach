<?php

declare(strict_types=1);

namespace Reach\Tests;

use Unity\Testing\Doubles\InMemoryPasswordCredentialRepository;
use Reach\Auth\OutreachEligibility;
use Reach\Auth\PasswordPolicy;
use Reach\Auth\PasswordResetMailer;
use Reach\Auth\PasswordAuthenticator;
use Reach\Core\RateLimiter;
use Reach\Rest\PasswordAuthController;
use Reach\Session\SessionCookie;
use Reach\Tests\Fixtures\MemberStub;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The one rule that decides who may sign in to Reach.
 *
 * It used to be written out three times and the copies had drifted:
 * `/auth/login` accepted any telephone responder while OAuth required a
 * current certification, so an uncertified responder with a password
 * could get a session that the same person could not get through a
 * provider. The rule lives in one place now, and the last two tests here
 * exist specifically to stop that gap reopening — they drive the
 * password controller end to end rather than testing the rule in
 * isolation, because testing the rule alone is exactly what let the
 * controller drift away from it.
 */

beforeEach(function () {
    /**
     * @param array<int, MemberStub> $members
     */
    $this->controllerWith = function (
        array $members,
        InMemoryPasswordCredentialRepository $credentials,
    ): PasswordAuthController {
        $repository = new InMemoryMemberRepository($members);

        return new PasswordAuthController(
            new PasswordAuthenticator(
                $credentials,
                $repository,
                new PasswordResetMailer(),
                new PasswordPolicy(),
            ),
            new SessionCookie(),
            $repository,
            new SpyAuditLogger(),
            new RateLimiter(),
        );
    };
});

test('twelfth stepper is admitted', function () {
    $this->assertTrue(OutreachEligibility::permits(
        new MemberStub(personalEmail: 'a@example.com', twelfthStepper: true),
    ));
});

test('certified telephone responder is admitted', function () {
    $this->assertTrue(OutreachEligibility::permits(new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: false,
        telephoneResponder: true,
        responderCertification: ResponderCertification::Certified,
    )));
});

test('uncertified telephone responder is refused', function (ResponderCertification $certification) {
    $this->assertFalse(OutreachEligibility::permits(new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: false,
        telephoneResponder: true,
        responderCertification: $certification,
    )));
})->with('uncertifiedStates');

/** @return array<string, array{0: ResponderCertification}> */
dataset('uncertifiedStates', function (): array {
    return [
        'none'        => [ResponderCertification::None],
        'applied'     => [ResponderCertification::Applied],
        'in training' => [ResponderCertification::InTraining],
        'pending'     => [ResponderCertification::Pending],
    ];
});

test('twelfth stepper is admitted even when also an uncertified responder', function () {
    // The two roles are independent, and the 12th-step role is
    // sufficient on its own — an uncertified responder badge must not
    // subtract an entitlement the member already has.
    $this->assertTrue(OutreachEligibility::permits(new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: true,
        telephoneResponder: true,
        responderCertification: ResponderCertification::InTraining,
    )));
});

test('panellist is admitted without being a responder', function () {
    $this->assertTrue(OutreachEligibility::permits(
        new MemberStub(personalEmail: 'a@example.com', twelfthStepper: false, telephonePanellist: true),
    ));
});

test('panellist is admitted as an uncertified responder', function (ResponderCertification $certification) {
    $this->assertTrue(OutreachEligibility::permits(new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: false,
        telephoneResponder: true,
        responderCertification: $certification,
        telephonePanellist: true,
    )));
})->with('uncertifiedStates');

test('suspended member is refused whatever else they are', function (bool $twelfth, bool $responder, bool $panellist) {
    $member = new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: $twelfth,
        telephoneResponder: $responder,
        responderCertification: ResponderCertification::Suspended,
        telephonePanellist: $panellist,
    );

    $this->assertFalse(OutreachEligibility::permits($member));
    $this->assertTrue(OutreachEligibility::isSuspended($member));
    $this->assertSame('reach_suspended', OutreachEligibility::refusal($member)->get_error_code());
})->with([
    'responder'            => [false, true, false],
    'twelfth stepper too'  => [true, true, false],
    'panellist too'        => [false, true, true],
    // Taking the role off leaves the stage stored, so it must not let them in.
    'no longer responder'  => [true, false, true],
]);

test('only a suspension is refused as one', function () {
    $this->assertFalse(OutreachEligibility::isSuspended(null));
    $this->assertSame('reach_not_eligible', OutreachEligibility::refusal(null)->get_error_code());
    $this->assertSame('reach_not_eligible', OutreachEligibility::refusal(new MemberStub(
        personalEmail: 'a@example.com',
        twelfthStepper: false,
        telephoneResponder: true,
        responderCertification: ResponderCertification::Pending,
    ))->get_error_code());
});

test('member with no role is refused', function () {
    $this->assertFalse(OutreachEligibility::permits(
        new MemberStub(personalEmail: 'a@example.com', twelfthStepper: false),
    ));
});

test('null is refused', function () {
    // No member matched the verified email. Callers pass a lookup
    // result straight in, so this must be a refusal rather than a
    // TypeError.
    $this->assertFalse(OutreachEligibility::permits(null));
});

// --- the regression this class was created for ------------------------
test('password login refuses an uncertified responder', function () {
    // The bug: this path accepted any telephone responder, so an
    // uncertified one could sign in by password while being refused
    // by OAuth. (This was an In Training responder until they were let
    // in to train; Pending is refused as In Training then was.)
    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('trainee@example.com', 'correcthorse10');

    $controller = ($this->controllerWith)(
        [new MemberStub(
            personalEmail: 'trainee@example.com',
            twelfthStepper: false,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Pending,
        )],
        $credentials,
    );

    $result = $controller->login(new WP_REST_Request([
        'email'    => 'trainee@example.com',
        'password' => 'correcthorse10',
    ]));

    $this->assertInstanceOf(WP_Error::class, $result);
    $this->assertSame('reach_not_eligible', $result->get_error_code());
    $this->assertSame(403, $result->get_error_data()['status'] ?? null);
});

test('password login lets a responder in training sign in to train', function () {
    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('trainee@example.com', 'correcthorse10');

    $controller = ($this->controllerWith)(
        [new MemberStub(
            personalEmail: 'trainee@example.com',
            twelfthStepper: false,
            telephoneResponder: true,
            responderCertification: ResponderCertification::InTraining,
        )],
        $credentials,
    );

    $result = $controller->login(new WP_REST_Request([
        'email'    => 'trainee@example.com',
        'password' => 'correcthorse10',
    ]));

    $this->assertInstanceOf(WP_REST_Response::class, $result);
    $this->assertStringContainsString('/reach/home', $result->get_data()['redirect']);
});

test('password login tells a suspended member so, but only with the right password', function () {
    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('suspended@example.com', 'correcthorse10');

    $controller = ($this->controllerWith)(
        [new MemberStub(
            personalEmail: 'suspended@example.com',
            twelfthStepper: true,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Suspended,
        )],
        $credentials,
    );
    $login = static fn (string $password) => $controller->login(new WP_REST_Request([
        'email'    => 'suspended@example.com',
        'password' => $password,
    ]));

    $refused = $login('correcthorse10');
    $this->assertInstanceOf(WP_Error::class, $refused);
    $this->assertSame('reach_suspended', $refused->get_error_code());
    $this->assertSame(403, $refused->get_error_data()['status'] ?? null);
    $this->assertStringContainsString('suspended', $refused->get_error_message());

    $guessed = $login('wrong-password');
    $this->assertInstanceOf(WP_Error::class, $guessed);
    $this->assertSame('reach_invalid_credentials', $guessed->get_error_code());
});

test('password login still admits a certified responder', function () {
    // The other half of the fix: tightening the gate must not lock
    // out the people it is meant to admit.
    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('responder@example.com', 'correcthorse10');

    $controller = ($this->controllerWith)(
        [new MemberStub(
            personalEmail: 'responder@example.com',
            twelfthStepper: false,
            telephoneResponder: true,
            responderCertification: ResponderCertification::Certified,
        )],
        $credentials,
    );

    $result = $controller->login(new WP_REST_Request([
        'email'    => 'responder@example.com',
        'password' => 'correcthorse10',
    ]));

    $this->assertNotInstanceOf(WP_Error::class, $result);
});

test('password login admits a panellist who is not a responder', function () {
    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('panellist@example.com', 'correcthorse10');

    $controller = ($this->controllerWith)(
        [new MemberStub(
            personalEmail: 'panellist@example.com',
            twelfthStepper: false,
            telephonePanellist: true,
        )],
        $credentials,
    );

    $result = $controller->login(new WP_REST_Request([
        'email'    => 'panellist@example.com',
        'password' => 'correcthorse10',
    ]));

    $this->assertNotInstanceOf(WP_Error::class, $result);
});
