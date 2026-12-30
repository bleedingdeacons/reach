<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicyRepository;

/**
 * Ask a responder to accept the privacy policy, and record that they did.
 *
 * Sending the policy is not acceptance. The email carries a personal link to
 * a page with an "I accept" button, and only pressing the button counts: mail
 * scanners open links by themselves, so opening the page must change nothing.
 *
 * Only the hash of the link's token is kept, on the member's own record, so it
 * goes when they do. A new email replaces the old link, and accepting uses it
 * up.
 *
 * Somebody who can already sign in needs no link: they are asked when they do,
 * see {@see awaiting()}.
 */
final class PrivacyInvitations
{
    /** Where the token's hash and expiry are kept on the member. */
    public const TOKEN_KEY = 'ReachPrivacyToken';
    public const EXPIRES_KEY = 'ReachPrivacyExpires';

    /** How acceptance was given, as recorded on the member. Register's is "register-app". */
    public const METHOD = 'reach-web';

    private const LIFETIME = 30 * 24 * 60 * 60;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly MemberRevisor $revisor,
        private readonly PrivacyPolicyRepository $policies,
        private readonly PrivacyInvitationMailer $mailer,
    ) {
    }

    /** The policy people are being asked to accept; null when there is none. */
    public function policy(): ?PrivacyPolicy
    {
        $policy = $this->policies->findActive();

        return $policy !== null && trim($policy->getPolicy()) !== '' ? $policy : null;
    }

    /**
     * The policy to ask $member to accept now that they are signed in; null
     * when they have accepted this version of it, or there is none.
     *
     * Any other version counts as out of date. Versions are free text ("1.0",
     * "2026-05"), so there is no telling which of two is the newer, and the
     * active one is the one in force.
     */
    public function awaiting(?Member $member): ?PrivacyPolicy
    {
        $policy = $member !== null ? $this->policy() : null;
        if ($policy === null) {
            return null;
        }

        $isCurrent = $member->isGdprAccepted()
            && trim($member->getGdprAcceptanceVersion()) === trim($policy->getVersion());

        return $isCurrent ? null : $policy;
    }

    /** Email $member the policy, saying that $sender has added them. */
    public function send(Member $member, Member $sender): InvitationResult
    {
        $policy = $this->policy();
        if ($policy === null) {
            return InvitationResult::NoPolicy;
        }

        $token = bin2hex(random_bytes(32));

        // Stored before sending: a link that arrives has to work.
        $member->setUnityExtendedValue(self::TOKEN_KEY, self::hash($token));
        $member->setUnityExtendedValue(self::EXPIRES_KEY, (string) (time() + self::LIFETIME));

        if (!$this->mailer->send($member, $sender, $policy, $token)) {
            $this->discard($member);

            return InvitationResult::Failed;
        }

        return InvitationResult::Sent;
    }

    /** The member a link belongs to, or null if it is wrong, used or expired. */
    public function memberFor(string $token): ?Member
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        $member = $this->members->findByValue(self::TOKEN_KEY, self::hash($token));
        if ($member === null) {
            return null;
        }

        return (int) $member->getUnityExtendedValue(self::EXPIRES_KEY) >= time() ? $member : null;
    }

    /**
     * Record that $member accepted $policy, keeping the wording they saw.
     *
     * @param string $acceptedAt When, as Y-m-d H:i:s in UTC.
     * @return bool False when it could not be saved; the link still works.
     */
    public function accept(Member $member, PrivacyPolicy $policy, string $acceptedAt): bool
    {
        $saved = $this->members->update($this->revisor->revise(
            $member,
            gdprAccepted: true,
            gdprAcceptedAt: $acceptedAt,
            gdprAcceptanceVersion: $policy->getVersion(),
            gdprAcceptanceMethod: self::METHOD,
            gdprAcceptanceStatement: $policy->getPolicy(),
        ));

        if ($saved) {
            $this->discard($member);
        }

        return $saved;
    }

    /**
     * Email $member a copy of what they accepted, for them to keep.
     *
     * @return bool False when it could not be sent; the acceptance stands.
     */
    public function sendCopy(Member $member, PrivacyPolicy $policy, string $acceptedAt): bool
    {
        return $member->getPersonalEmail() !== ''
            && $this->mailer->sendCopy($member, $policy, $acceptedAt, self::METHOD);
    }

    /**
     * Identifies a policy's exact wording, so the page can say which one was
     * on screen when the button was pressed. Policies can be edited in place,
     * so the ID alone would not.
     */
    public static function fingerprint(PrivacyPolicy $policy): string
    {
        return hash('sha256', $policy->getId() . "\n" . $policy->getVersion() . "\n" . $policy->getPolicy());
    }

    private function discard(Member $member): void
    {
        $member->deleteUnityExtendedValue(self::TOKEN_KEY);
        $member->deleteUnityExtendedValue(self::EXPIRES_KEY);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
