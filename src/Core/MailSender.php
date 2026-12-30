<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

use function add_action;

/**
 * Gives email sent with PHP's mail() a sender, when nothing else has.
 *
 * PHP 8.6.1 crashes outright when mail() is called without its last argument,
 * which is how WordPress calls it unless there is a sender to pass there. The
 * request dies with nothing logged: somebody accepting the privacy policy got
 * an error after their acceptance had been saved, and no copy.
 *
 * It covers every email the site sends that way, as they would all crash. A
 * site that sends by SMTP never calls mail() and is left alone.
 */
final class MailSender
{
    public function register(): void
    {
        // Last, so a sender set by anything else is kept.
        add_action('phpmailer_init', [$this, 'setSender'], PHP_INT_MAX);
    }

    /** @param \PHPMailer\PHPMailer\PHPMailer $mailer */
    public function setSender(object $mailer): void
    {
        if ($mailer->Mailer === 'mail' && $mailer->Sender === '') {
            $mailer->Sender = $mailer->From;
        }
    }
}
