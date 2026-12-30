<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

use function add_action;
use function function_exists;

/**
 * Sends email through the server's sendmail program, not PHP's mail().
 *
 * PHP 8.6's mail() can crash PHP outright, with nothing logged: somebody
 * accepting the privacy policy got an error after their acceptance had been
 * saved, and no copy. Having PHPMailer run sendmail itself gets the message
 * out without calling mail(). Confur does the same.
 *
 * It covers every email the site sends, as they would all crash.
 */
final class SendmailTransport
{
    public function register(): void
    {
        // Last, so a site set up for SMTP has said so by now.
        add_action('phpmailer_init', [$this, 'useSendmail'], PHP_INT_MAX);
    }

    /**
     * Only replaces mail(): a site sending by SMTP keeps doing so. PHPMailer
     * runs sendmail with popen(), which some hosts disable.
     *
     * @param \PHPMailer\PHPMailer\PHPMailer $mailer
     */
    public function useSendmail(object $mailer): void
    {
        if ($mailer->Mailer === 'mail' && function_exists('popen')) {
            $mailer->isSendmail();
        }
    }
}
