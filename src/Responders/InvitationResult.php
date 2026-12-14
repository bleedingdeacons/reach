<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

/** What became of an attempt to email somebody the privacy policy. */
enum InvitationResult: string
{
    case Sent = 'sent';
    case NoPolicy = 'no_policy';
    case Failed = 'failed';
}
