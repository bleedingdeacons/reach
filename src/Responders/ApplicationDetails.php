<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use function is_email;

/**
 * What somebody typed into the Apply or Recommend form, checked.
 *
 * The same rules as {@see ResponderDetails}, with a home group as well. Worded
 * to suit both somebody applying and somebody recommending someone else.
 * The browser checks them first; this is the check that counts.
 */
final class ApplicationDetails
{
    private function __construct(
        public readonly string $name,
        public readonly string $mobile,
        public readonly string $email,
        public readonly int $groupId,
    ) {
    }

    /**
     * @param array<int, string> $groups The groups they could choose from.
     *
     * @return self|array<string, string> The details, or a message for each
     *                                    field that is wrong.
     */
    public static function check(
        string $name,
        string $mobile,
        string $email,
        int $groupId,
        array $groups,
    ): self|array {
        $name   = trim($name);
        $mobile = trim($mobile);
        $email  = strtolower(trim($email));
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Enter an anonymous name.';
        } elseif (mb_strlen($name, 'UTF-8') > ResponderDetails::NAME_MAX) {
            $errors['name'] = sprintf('Keep the name to %d characters or fewer.', ResponderDetails::NAME_MAX);
        }

        if ($mobile === '') {
            $errors['mobile'] = 'Enter a mobile number.';
        } elseif (!ResponderDetails::isPhoneNumber($mobile)) {
            $errors['mobile'] = 'That does not look like a phone number.';
        }

        if ($email === '') {
            $errors['email'] = 'Enter an email address.';
        } elseif (strlen($email) > ResponderDetails::EMAIL_MAX || is_email($email) === false) {
            $errors['email'] = 'That does not look like an email address.';
        } elseif (ResponderDetails::isIntergroupAddress($email)) {
            $errors['email'] = 'Enter a personal email address. An intergroup address goes to whoever '
                . 'holds the position.';
        }

        if (!isset($groups[$groupId])) {
            $errors['group'] = 'Choose a home group.';
        }

        return $errors !== [] ? $errors : new self($name, $mobile, $email, $groupId);
    }
}
