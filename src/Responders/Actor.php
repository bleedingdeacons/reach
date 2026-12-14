<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\Interfaces\Member;

/**
 * Says who did something, in the form Scrutiny's audit log reads.
 *
 * Reach's visitors are not WordPress users, so without this an audit row
 * would not say who acted. Anonymous name and member ID only, never an email.
 */
final class Actor
{
    /** @param string $result What they did, shown after their name. */
    public static function detail(?Member $member, string $result = ''): string
    {
        $name = $member !== null ? trim($member->getAnonymousName()) : '';

        $detail = $member !== null && $name !== ''
            ? sprintf('caller:%s#%d', $name, $member->getId())
            : 'caller:unknown';

        return $result !== '' ? $detail . ';result:' . $result : $detail;
    }
}
