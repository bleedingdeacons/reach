<?php

declare(strict_types=1);

namespace Reach\Tests;

use Reach\Core\MailSender;

/**
 * {@see MailSender}: PHP 8.6.1 crashes in mail() unless there is a sender.
 */

function mailerWith(string $mailer, string $sender): object
{
    return (object) ['Mailer' => $mailer, 'From' => 'site@example.com', 'Sender' => $sender];
}

test('email sent with mail() is given a sender', function () {
    $mailer = mailerWith('mail', '');
    (new MailSender())->setSender($mailer);

    expect($mailer->Sender)->toBe('site@example.com');
});

test('a sender already set is kept, and SMTP is left alone', function (string $how, string $sender) {
    $mailer = mailerWith($how, $sender);
    (new MailSender())->setSender($mailer);

    expect($mailer->Sender)->toBe($sender);
})->with(['already set' => ['mail', 'bounces@example.com'], 'SMTP' => ['smtp', '']]);

test('it listens for every email', function () {
    (new MailSender())->register();

    $this->assertActionAdded('phpmailer_init', false, 'every email has to pass through it');
});
