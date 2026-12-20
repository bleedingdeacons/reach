<?php

declare(strict_types=1);

namespace Reach\Auth;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\Interfaces\Member;
use Unity\Members\ResponderCertification;
use WP_Error;

/**
 * The single answer to "may this member sign in to Reach?".
 *
 * Reach is for members who handle outreach calls: 12th-step volunteers,
 * and certified telephone responders on the helpline. It is also for the
 * panellists who look after those responders, whether or not they are
 * responders, or certified, themselves. A responder who is neither and who
 * has only Applied, or is Pending has not been cleared to take helpline
 * calls and is turned away — that distinction is the substance of this
 * rule, not a formality. One who is In Training is let in to practise on
 * made-up data ({@see trains()}), which is a different thing from being
 * let in ({@see permits()}).
 *
 * <b>A suspended member is refused whatever else they are.</b> Being a
 * 12th stepper or a panellist does not get them in, and neither does
 * taking the responder role off them, which leaves the suspension stored.
 * They are told why ({@see refusal()}), but only once they have proved
 * who they are.
 *
 * <b>Why this class exists.</b> The rule used to be written out three
 * times — in {@see \Reach\Rest\OAuthController::assertMemberAllowed()},
 * in {@see PasswordAuthenticator::isEligibleMember()}, and in
 * {@see \Reach\Rest\PasswordAuthController::eligibleMember()} — with
 * each copy carrying a docblock claiming to be "kept in lockstep" with
 * the others. They were not. The third omitted the certification check
 * entirely, so an uncertified telephone responder who had set a password
 * could obtain a session through `/auth/login` while the same person was
 * refused through OAuth and could not even be sent a reset link.
 *
 * Three copies of a security rule will drift again given the chance, so
 * there is one now and the call sites ask it rather than restating it.
 *
 * <b>Deliberately static, and deliberately taking a Member.</b> Nothing
 * here needs a repository — each caller already holds the member, or has
 * its own reason for how it looks one up — so making this injectable
 * would have meant changing three constructors and every test that
 * builds them, to no benefit. Resolving an email to a member stays the
 * caller's business; deciding whether that member may sign in does not.
 *
 * Sentinel's Monitor module keeps a copy of this rule
 * (Sentinel\Monitor\Auth\OutreachEligibility), without the panellists:
 * being one opens Reach, not Monitor.
 */
final class OutreachEligibility
{
    /**
     * Whether a member may hold a Reach session. Null — no member
     * matched the verified email — is refused, so callers can pass a
     * lookup result straight in.
     */
    public static function permits(?Member $member): bool
    {
        if ($member === null || self::isSuspended($member)) {
            return false;
        }

        if ($member->isTwelfthStepper() || $member->isTelephonePanellist()) {
            return true;
        }

        return $member->isTelephoneResponder()
            && $member->getResponderCertification()->isCertified();
    }

    /**
     * Whether a member may sign in to train, though not to use Reach.
     *
     * A telephone responder whose certification is In Training, and whom
     * {@see permits()} does not let in some other way. They are shown the
     * made-up directory and rota of {@see \Reach\Training\TrainingMode},
     * never a real member's details; that is what lets them in at all.
     * A trainee who is also a 12th stepper or a panellist is let in by
     * those, to the real thing, as before.
     */
    public static function trains(?Member $member): bool
    {
        return $member !== null
            && !self::permits($member)
            && $member->isTelephoneResponder()
            && $member->getResponderCertification() === ResponderCertification::InTraining;
    }

    /**
     * Whether a member may hold a session of either kind: the sign-in
     * gate. What the session may then do is {@see permits()} or
     * {@see trains()}, asked again on every request by
     * {@see \Reach\Session\CurrentSession}.
     */
    public static function admits(?Member $member): bool
    {
        return self::permits($member) || self::trains($member);
    }

    public static function isSuspended(?Member $member): bool
    {
        return $member?->getResponderCertification()->isSuspended() ?? false;
    }

    /**
     * The error for somebody {@see permits()} has turned away.
     *
     * Says whether they are suspended, so return it only to a caller who
     * has proved the email is theirs.
     */
    public static function refusal(?Member $member): WP_Error
    {
        if (self::isSuspended($member)) {
            return new WP_Error(
                'reach_suspended',
                'You can\'t sign in to Reach while your telephone responder certification is suspended. Please contact BADI Support.',
                ['status' => 403],
            );
        }

        return new WP_Error(
            'reach_not_eligible',
            'This account is not registered to use Reach. Please contact your intergroup if you believe this is in error.',
            ['status' => 403],
        );
    }
}
