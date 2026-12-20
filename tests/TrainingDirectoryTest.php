<?php

declare(strict_types=1);

namespace Reach\Tests;

use Reach\CallAttempts\ResponsivenessScorer;
use Reach\Distance\Haversine;
use Reach\Geocoding\Coordinates;
use Reach\Training\TrainingDirectory;
use Reach\Training\TrainingMember;
use Unity\Members\Availability;
use Unity\Members\Interfaces\Member;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;

/**
 * Tests for {@see TrainingDirectory}: that it is made up, that it is
 * read-only, and that it has somebody to find for every search the find
 * page can make.
 */

/** BS1's centroid, as postcodes.io gives it: where a trainee is told to search. */
function trainingCentre(): Coordinates
{
    return new Coordinates(51.45324558706459, -2.593828108208961);
}

/** The nearest of a member's areas to the centre, in km. */
function trainingDistance(Member $member): float
{
    $places = TrainingDirectory::places();
    $best = INF;
    foreach (explode('|', $member->getArea()) as $area) {
        $best = min($best, Haversine::kilometres(trainingCentre(), $places[$area]));
    }

    return $best;
}

/** @return list<Member> */
function trainingSteppers(): array
{
    return array_values(array_filter(
        (new TrainingDirectory())->findAll(),
        static fn (Member $m): bool => $m->isTwelfthStepper(),
    ));
}

test('every name is a first name and an initial, and no two are the same', function () {
    $names = array_map(static fn (Member $m): string => $m->getAnonymousName(), (new TrainingDirectory())->findAll());

    expect($names)->each->toMatch('/^[A-Z][a-z]+ [A-Z]\.$/')
        ->and(array_unique($names))->toHaveCount(count($names));
});

test('every number is one Ofcom keeps for drama, so it rings nobody', function () {
    foreach ((new TrainingDirectory())->findAll() as $member) {
        if ($member->getMobileNumber() !== '') {
            expect($member->getMobileNumber())->toMatch('/^07700 900\d{3}$/');
        }
        if ($member->getLandlineNumber() !== '') {
            expect($member->getLandlineNumber())->toMatch('/^0117 496 0\d{3}$/');
        }
        expect($member->getMobileNumber() . $member->getLandlineNumber())->not->toBe('');
    }
});

test('ids are unique and far above any real post id', function () {
    $ids = array_map(static fn (Member $m): int => $m->getId(), (new TrainingDirectory())->findAll());

    expect(array_unique($ids))->toHaveCount(count($ids))
        ->and(min($ids))->toBeGreaterThanOrEqual(TrainingDirectory::FIRST_ID);
});

test('every distance step has a 12th stepper for every combination of genders', function () {
    $combinations = [
        ['accepts-male'], ['accepts-female'], ['accepts-non-binary'],
        ['accepts-male', 'accepts-female'], ['accepts-male', 'accepts-non-binary'],
        ['accepts-female', 'accepts-non-binary'],
        ['accepts-male', 'accepts-female', 'accepts-non-binary'],
    ];
    // The find page's distance buttons.
    $steps = [[0.0, 1.0], [1.0, 2.0], [2.0, 5.0], [5.0, 10.0]];

    foreach ($steps as [$from, $to]) {
        foreach ($combinations as $accepts) {
            $found = array_filter(trainingSteppers(), static fn (Member $m): bool => $m->getAccepts() === $accepts
                && trainingDistance($m) > $from
                && trainingDistance($m) <= $to);

            expect($found)->not->toBeEmpty(sprintf('Nobody %s–%s km accepting %s', $from, $to, implode(', ', $accepts)));
        }
    }
});

test('the 12th steppers show every kind of answer the find page shows', function () {
    $steppers = trainingSteppers();
    $times = [];
    foreach ($steppers as $m) {
        foreach ($m->getAvailability() as $time) {
            $times[$time->value] = true;
        }
    }
    $contact = static fn (Member $m): string => match (true) {
        $m->getMobileNumber() === ''   => 'landline only',
        $m->getLandlineNumber() === '' => 'mobile only',
        default                        => 'both, ' . $m->getPreferredContact()->value,
    };
    $directory = new TrainingDirectory();
    $badges = array_map(static fn (Member $m): string => $directory->badgeFor($m->getId()) ?? 'none', $steppers);

    expect(array_keys($times))->toEqualCanonicalizing(array_map(static fn (Availability $a): string => $a->value, Availability::cases()))
        ->and(array_values(array_unique(array_map(static fn (Member $m): bool => $m->hasTransport(), $steppers))))->toEqualCanonicalizing([true, false])
        ->and(array_values(array_unique(array_map($contact, $steppers))))->toEqualCanonicalizing(['landline only', 'mobile only', 'both, Mobile', 'both, Landline'])
        ->and(array_values(array_unique($badges)))->toEqualCanonicalizing([
            'none',
            ResponsivenessScorer::BADGE_REACHED,
            ResponsivenessScorer::BADGE_QUIET,
            ResponsivenessScorer::BADGE_BAD_NUMBER,
        ]);
});

test('some cover two areas, one accepts nobody, and some are out of reach', function () {
    $steppers = trainingSteppers();

    expect(array_filter($steppers, static fn (Member $m): bool => str_contains($m->getArea(), '|')))->not->toBeEmpty()
        ->and(array_filter($steppers, static fn (Member $m): bool => $m->getAccepts() === []))->not->toBeEmpty()
        ->and(array_filter($steppers, static fn (Member $m): bool => trainingDistance($m) > 10.0))->not->toBeEmpty();
});

test('every area a training member lives in is a known place', function () {
    $places = TrainingDirectory::places();
    foreach (trainingSteppers() as $member) {
        foreach (explode('|', $member->getArea()) as $area) {
            expect($places)->toHaveKey($area);
        }
    }
});

test('the responders are mostly certified, with one of each other stage', function () {
    $directory = new TrainingDirectory();
    $stages = array_map(
        static fn (Member $m): string => $m->getResponderCertification()->value,
        $directory->findTelephoneResponders(),
    );

    expect(array_values(array_unique($stages)))->toEqualCanonicalizing(array_values(array_map(
        static fn (ResponderCertification $c): string => $c->value,
        array_filter(ResponderCertification::cases(), static fn ($c): bool => $c !== ResponderCertification::None),
    )))
        ->and(count($directory->rotaResponders()))->toBeGreaterThan(count($stages) / 2)
        ->and($directory->rotaResponders())->each->toBeInstanceOf(TrainingMember::class);

    foreach ($directory->findTelephoneResponders() as $responder) {
        expect($responder->isTwelfthStepper())->toBeFalse()
            ->and($responder->getMobileNumber())->not->toBe('');
    }
});

test('nothing can be written to it, and nobody signs in as one of them', function () {
    $directory = new TrainingDirectory();
    $member = $directory->findAll()[0];

    expect($directory->create('Someone'))->toBe(0)
        ->and($directory->save($member))->toBeFalse()
        ->and($directory->update($member))->toBeFalse()
        ->and($directory->delete($member->getId()))->toBeFalse()
        ->and($directory->findByEmail(''))->toBeNull()
        ->and($directory->findByValue('AppleUserId', 'x'))->toBeNull()
        ->and($directory->findById($member->getId()))->toBe($member)
        ->and($directory->findById(1))->toBeNull()
        ->and($directory->count())->toBe(count($directory->findAll()));

    $member->setUnityExtendedValue('Key', 'value');
    expect($member->getUnityExtendedValue('Key'))->toBeNull();
});

test('a member with one number is rung on it, whatever they prefer', function () {
    $landlineOnly = new TrainingMember(1, 'A B.', landlineNumber: '0117 496 0001', preferredContact: PreferredContact::Mobile);
    $mobileOnly = new TrainingMember(2, 'C D.', mobileNumber: '07700 900001', preferredContact: PreferredContact::Landline);

    expect($landlineOnly->getPreferredContact())->toBe(PreferredContact::Landline)
        ->and($mobileOnly->getPreferredContact())->toBe(PreferredContact::Mobile);
});
