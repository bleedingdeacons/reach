<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\PreferredContact;

use function apply_filters;
use function is_email;

/**
 * What a panellist typed to add a responder, checked.
 *
 * The browser checks the same things first, for the sake of a quick answer;
 * this is the check that counts.
 */
final class ResponderDetails
{
    private const NAME_MAX = 100;
    private const EMAIL_MAX = 254;

    private function __construct(
        public readonly string $name,
        public readonly string $email,
        public readonly string $mobile,
        public readonly string $landline,
        public readonly PreferredContact $preferredContact,
    ) {
    }

    /**
     * @return self|array<string, string> The details, or a message for each
     *                                    field that is wrong.
     */
    public static function check(
        string $name,
        string $email,
        string $mobile,
        string $landline,
        string $preferred,
    ): self|array {
        $name     = trim($name);
        $email    = strtolower(trim($email));
        $mobile   = trim($mobile);
        $landline = trim($landline);
        $errors   = [];

        if ($name === '') {
            $errors['name'] = 'Enter their anonymous name.';
        } elseif (mb_strlen($name, 'UTF-8') > self::NAME_MAX) {
            $errors['name'] = sprintf('Keep the name to %d characters or fewer.', self::NAME_MAX);
        }

        if ($email === '') {
            $errors['email'] = 'Enter their email address.';
        } elseif (strlen($email) > self::EMAIL_MAX || is_email($email) === false) {
            $errors['email'] = 'That does not look like an email address.';
        } elseif (self::isIntergroupAddress($email)) {
            $errors['email'] = 'Enter their own email address. An intergroup address goes to whoever '
                . 'holds the position, not to them.';
        }

        if ($mobile === '') {
            $errors['mobile'] = 'Enter their mobile number.';
        } elseif (!self::isPhoneNumber($mobile)) {
            $errors['mobile'] = 'That does not look like a phone number.';
        }

        if ($landline !== '' && !self::isPhoneNumber($landline)) {
            $errors['landline'] = 'That does not look like a phone number.';
        }

        $contact = PreferredContact::tryFrom($preferred) ?? PreferredContact::Mobile;
        if ($contact === PreferredContact::Landline && $landline === '') {
            $errors['landline'] = 'Enter a landline number, or choose to ring the mobile.';
        }

        return $errors !== [] ? $errors : new self($name, $email, $mobile, $landline, $contact);
    }

    /**
     * The rule Amber applies to the same field in WordPress, which a member
     * added here does not go through. Its filter is asked too, so a site that
     * has changed the list there has changed it here.
     */
    private static function isIntergroupAddress(string $email): bool
    {
        $domains = apply_filters('amber_intergroup_email_domains', ['aa-bristol.org']);

        foreach (is_array($domains) ? $domains : ['aa-bristol.org'] as $domain) {
            $domain = is_string($domain) ? strtolower(trim($domain)) : '';
            if ($domain !== '' && str_contains($email, $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ten to fifteen digits, allowing for the ways people space them out.
     * Fifteen is the longest an international number can be.
     */
    private static function isPhoneNumber(string $value): bool
    {
        if (preg_match('/^\+?[0-9 ().-]+$/', $value) !== 1) {
            return false;
        }

        $digits = strlen((string) preg_replace('/\D/', '', $value));

        return $digits >= 10 && $digits <= 15;
    }
}
