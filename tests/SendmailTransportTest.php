<?php

declare(strict_types=1);

namespace Reach\Tests;

use Reach\Core\SendmailTransport;

/**
 * {@see SendmailTransport}: PHP 8.6's mail() can crash PHP, so it is not used.
 */

test('only mail() is swapped for sendmail', function (string $before, string $after) {
    $mailer = new class ($before) {
        public function __construct(public string $Mailer)
        {
        }

        public function isSendmail(): void
        {
            $this->Mailer = 'sendmail';
        }
    };

    (new SendmailTransport())->useSendmail($mailer);

    expect($mailer->Mailer)->toBe($after);
})->with(['mail()' => ['mail', 'sendmail'], 'SMTP' => ['smtp', 'smtp']]);

test('it listens for every email', function () {
    (new SendmailTransport())->register();

    $this->assertActionAdded('phpmailer_init', false, 'every email has to pass through it');
});
