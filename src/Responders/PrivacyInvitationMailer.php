<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\Interfaces\Member;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;

use function add_query_arg;
use function get_bloginfo;
use function home_url;
use function wp_mail;
use function wp_strip_all_tags;

/**
 * Emails a responder the privacy policy: with their link to accept it, and
 * again as a copy to keep once they have.
 *
 * Plain text, like Reach's other emails. The policy is written in WordPress's
 * editor, so its markup is turned into line breaks here; the page the link
 * opens shows it as it was written.
 */
final class PrivacyInvitationMailer
{
    /** @return bool Whether WordPress accepted the email for delivery. */
    public function send(
        Member $member,
        Member $sender,
        PrivacyPolicy $policy,
        string $token,
    ): bool {
        $siteName = self::siteName();
        $link = add_query_arg('token', $token, home_url('/reach/privacy'));

        $lines = [
            sprintf('Hello %s,', $member->getAnonymousName()),
            '',
            sprintf(
                '%s has added you as a telephone responder for %s.',
                $sender->getAnonymousName(),
                $siteName
            ),
            '',
            'What we hold about you:',
            '',
            '- Anonymous name: ' . $member->getAnonymousName(),
            '- Email address: ' . $member->getPersonalEmail(),
            '- Mobile number: ' . ($member->getMobileNumber() !== '' ? $member->getMobileNumber() : 'none'),
            '- Landline number: ' . ($member->getLandlineNumber() !== '' ? $member->getLandlineNumber() : 'none'),
            '- That you are a telephone responder, and your training stage',
            '',
            'Please read our privacy policy, which is below. To accept it, open this',
            'link and press "I accept":',
            '',
            $link,
            '',
            'The link is personal to you and works for 30 days. You cannot be certified',
            'to take calls until you have accepted.',
            '',
            'If you were not expecting this, do not use the link. Contact us through',
            home_url('/') . ' and we will remove your details.',
            '',
            ...self::policyLines($policy),
        ];

        return self::mail($member, sprintf('[%s] Please read and accept our privacy policy', $siteName), $lines);
    }

    /**
     * The same details as the copy Register sends when it is the one asking.
     *
     * @param string $acceptedAt Y-m-d H:i:s in UTC.
     * @return bool Whether WordPress accepted the email for delivery.
     */
    public function sendCopy(Member $member, PrivacyPolicy $policy, string $acceptedAt, string $method): bool
    {
        return self::mail($member, sprintf('[%s] Your copy of the privacy policy you accepted', self::siteName()), [
            sprintf('Hello %s,', $member->getAnonymousName()),
            '',
            'Thank you for accepting our privacy policy. This is a copy for you to keep.',
            '',
            '- Name: ' . $member->getAnonymousName(),
            '- Email address: ' . $member->getPersonalEmail(),
            '- Accepted: ' . $acceptedAt . ' UTC',
            '- How: ' . $method,
            '- Policy version: ' . $policy->getVersion(),
            '',
            'If you did not do this, please contact us through ' . home_url('/'),
            '',
            ...self::policyLines($policy),
        ]);
    }

    /** @param list<string> $lines */
    private static function mail(Member $member, string $subject, array $lines): bool
    {
        return (bool) wp_mail(
            $member->getPersonalEmail(),
            $subject,
            implode("\n", $lines),
            ['Content-Type: text/plain; charset=UTF-8']
        );
    }

    private static function siteName(): string
    {
        $siteName = (string) get_bloginfo('name');

        return $siteName !== '' ? $siteName : 'Reach';
    }

    /** @return list<string> */
    private static function policyLines(PrivacyPolicy $policy): array
    {
        return [
            '----------------------------------------',
            sprintf('Privacy policy, version %s', $policy->getVersion()),
            '----------------------------------------',
            '',
            self::plainText($policy->getPolicy()),
        ];
    }

    private static function plainText(string $html): string
    {
        // Keep where a link goes, unless its text already says.
        $text = (string) preg_replace_callback(
            '/<a\s[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
            static fn (array $m): string => str_contains($m[2], trim($m[3])) ? $m[2] : $m[3] . ' (' . $m[2] . ')',
            $html
        );
        $text = (string) preg_replace('/<li[^>]*>/i', "\n- ", $text);
        $text = (string) preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = (string) preg_replace('/<\/(p|div|h[1-6]|ul|ol|tr|blockquote)>/i', "\n\n", $text);
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\n[ \t]*(\n[ \t]*)+/', "\n\n", $text));
    }
}
