<?php

declare(strict_types=1);

namespace Reach\Tests;

use Reach\Responders\Actor;
use Reach\Responders\ResponderDetails;
use Reach\Tests\Fixtures\MemberStub;
use Unity\Members\PreferredContact;

/**
 * {@see ResponderDetails}, the server's check on a new responder, and
 * {@see Actor}, which names whoever did something in the audit log.
 */

function checkDetails(string ...$changes): ResponderDetails|array
{
    return ResponderDetails::check(...($changes + [
        'name'      => 'Nina',
        'email'     => 'nina@example.com',
        'mobile'    => '07700 900123',
        'landline'  => '',
        'preferred' => 'Mobile',
    ]));
}

test('good details are tidied and kept', function () {
    $details = checkDetails(name: '  Nina B ', email: ' Nina@Example.COM ', mobile: ' +44 (0)7700-900123 ');

    expect($details)->toBeInstanceOf(ResponderDetails::class)
        ->and($details->name)->toBe('Nina B')
        ->and($details->email)->toBe('nina@example.com')
        ->and($details->mobile)->toBe('+44 (0)7700-900123')
        ->and($details->preferredContact)->toBe(PreferredContact::Mobile);
});

test('a landline can be the number to ring', function () {
    expect(checkDetails(landline: '0117 496 0123', preferred: 'Landline')->preferredContact)
        ->toBe(PreferredContact::Landline);
});

test('each mistake is reported against its field', function (array $changes, string $field) {
    expect(checkDetails(...$changes))->toBeArray()->toHaveCount(1)->toHaveKey($field);
})->with([
    'no name'                 => [['name' => ' '], 'name'],
    'a name too long'         => [['name' => str_repeat('é', 101)], 'name'],
    'no email'                => [['email' => ''], 'email'],
    'not an email'            => [['email' => 'nina at example'], 'email'],
    'an intergroup address'   => [['email' => 'Chair@mail.AA-Bristol.org'], 'email'],
    'no mobile'               => [['mobile' => ''], 'mobile'],
    'too few digits'          => [['mobile' => '07700 900'], 'mobile'],
    'too many digits'         => [['mobile' => '0770090012345678'], 'mobile'],
    'letters in the mobile'   => [['mobile' => '07700 900123 ext 4'], 'mobile'],
    'a bad landline'          => [['landline' => 'none'], 'landline'],
    'a landline not given'    => [['preferred' => 'Landline'], 'landline'],
]);

test('an actor is named by anonymous name and ID, and never by email', function () {
    $mary = new MemberStub('mary@example.com', id: 10, anonymousName: ' Mary ');

    expect(Actor::detail($mary))->toBe('caller:Mary#10')
        ->and(Actor::detail($mary, 'Done'))->toBe('caller:Mary#10;result:Done')
        ->and(Actor::detail(new MemberStub('x@example.com', anonymousName: '')))->toBe('caller:unknown')
        ->and(Actor::detail(null, 'Done'))->toBe('caller:unknown;result:Done');
});
