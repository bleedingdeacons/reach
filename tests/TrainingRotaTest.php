<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Training\TrainingBookings;
use Reach\Training\TrainingDirectory;
use Reach\Training\TrainingMember;
use Reach\Training\TrainingRota;
use Unity\Members\ResponderCertification;

/**
 * Tests for {@see TrainingRota}: Trusted's shapes, a rota that stays put,
 * and bookings that are the trainee's own and nobody else's.
 */

const TRAINING_TODAY = '2026-12-20';

function trainingTrainee(int $id = 42, string $name = 'Tara Q.'): TrainingMember
{
    return new TrainingMember($id, $name, telephoneResponder: true, certification: ResponderCertification::InTraining);
}

function trainingRota(): TrainingRota
{
    return new TrainingRota(new TrainingDirectory(), new TrainingBookings());
}

/** The first open shift on a day, by id. */
function trainingOpenShift(TrainingRota $rota, string $date): int
{
    foreach ($rota->forDate($date, trainingTrainee(), TRAINING_TODAY) as $shift) {
        if ($shift['is_open']) {
            return $shift['id'];
        }
    }
    throw new \RuntimeException('No open shift on ' . $date);
}

function trainingTakenShift(TrainingRota $rota, string $date): int
{
    foreach ($rota->forDate($date, trainingTrainee(), TRAINING_TODAY) as $shift) {
        if (!$shift['is_open']) {
            return $shift['id'];
        }
    }
    throw new \RuntimeException('No taken shift on ' . $date);
}

beforeEach(function () {
    WpState::$transients = [];
});

test('a day is six shifts, in the shape Trusted gives them', function () {
    $shifts = trainingRota()->forDate(TRAINING_TODAY, trainingTrainee(), TRAINING_TODAY);

    expect($shifts)->toHaveCount(count(TrainingRota::SHIFTS));
    foreach ($shifts as $slot => $shift) {
        expect(array_keys($shift))->toBe(['id', 'date', 'start', 'end', 'label', 'is_open', 'assignee', 'assignee_id', 'is_mine'])
            ->and(TrainingRota::decode($shift['id']))->toBe([TRAINING_TODAY, $slot])
            ->and($shift['is_mine'])->toBeFalse()
            ->and($shift['is_open'])->toBe($shift['assignee'] === '' && $shift['assignee_id'] === 0);
    }
});

test('the rota is the same every time, and only certified responders are on it', function () {
    $rota = trainingRota();
    $certified = array_map(static fn ($m): int => $m->getId(), (new TrainingDirectory())->rotaResponders());

    for ($day = 0; $day <= TrainingRota::DAYS_AHEAD; $day++) {
        $date = date('Y-m-d', strtotime(TRAINING_TODAY . " +{$day} days"));
        $shifts = $rota->forDate($date, trainingTrainee(), TRAINING_TODAY);
        $open = array_filter($shifts, static fn (array $s): bool => $s['is_open']);

        expect($rota->forDate($date, trainingTrainee(99), TRAINING_TODAY))->toBe($shifts)
            ->and(count($open))->toBeGreaterThanOrEqual(2);
        foreach ($shifts as $shift) {
            if (!$shift['is_open']) {
                expect($certified)->toContain($shift['assignee_id']);
            }
        }
    }
});

test('across a week some shifts are taken and some are open', function () {
    $rota = trainingRota();
    $open = 0;
    $taken = 0;
    for ($day = 0; $day < 7; $day++) {
        foreach ($rota->forDate(date('Y-m-d', strtotime(TRAINING_TODAY . " +{$day} days")), trainingTrainee(), TRAINING_TODAY) as $s) {
            $s['is_open'] ? $open++ : $taken++;
        }
    }

    expect($open)->toBeGreaterThan(5)->and($taken)->toBeGreaterThan(5);
});

test('days gone by are covered, and days beyond the rota have no shifts', function () {
    $rota = trainingRota();
    $yesterday = $rota->forDate('2026-12-19', trainingTrainee(), TRAINING_TODAY);

    expect(array_filter($yesterday, static fn (array $s): bool => $s['is_open']))->toBeEmpty()
        ->and($rota->forDate('2026-12-12', trainingTrainee(), TRAINING_TODAY))->toBe([])
        ->and($rota->forDate('2027-01-17', trainingTrainee(), TRAINING_TODAY))->toBe([])
        ->and($rota->forDate('2026-02-30', trainingTrainee(), TRAINING_TODAY))->toBe([]);
});

test('booking an open shift makes it theirs, and unbooking opens it again', function () {
    $rota = trainingRota();
    $id = trainingOpenShift($rota, '2026-12-22');

    expect($rota->book(trainingTrainee(), [$id], TRAINING_TODAY))
        ->toBe(['assigned' => [['rota_id' => $id, 'member_id' => 42]], 'skipped' => []]);

    $mine = array_values(array_filter(
        $rota->forDate('2026-12-22', trainingTrainee(), TRAINING_TODAY),
        static fn (array $s): bool => $s['id'] === $id,
    ))[0];
    expect($mine)->toMatchArray(['is_open' => false, 'is_mine' => true, 'assignee' => 'Tara Q.', 'assignee_id' => 42]);

    expect($rota->unbook(trainingTrainee(), $id, TRAINING_TODAY))->toBeTrue()
        ->and($rota->unbook(trainingTrainee(), $id, TRAINING_TODAY))->toBeFalse();

    $again = array_values(array_filter(
        $rota->forDate('2026-12-22', trainingTrainee(), TRAINING_TODAY),
        static fn (array $s): bool => $s['id'] === $id,
    ))[0];
    expect($again)->toMatchArray(['is_open' => true, 'is_mine' => false]);
});

test('a shift that is taken, gone by, or not on the rota is skipped', function () {
    $rota = trainingRota();
    $open = trainingOpenShift($rota, '2026-12-23');
    $taken = trainingTakenShift($rota, '2026-12-23');
    $past = TrainingRota::idFor('2026-12-19', 1);
    $beyond = TrainingRota::idFor('2027-03-01', 1);
    $rota->book(trainingTrainee(), [$open], TRAINING_TODAY);

    expect($rota->book(trainingTrainee(), [$open, $taken, $past, $beyond, 202612239, 7], TRAINING_TODAY))->toBe([
        'assigned' => [],
        'skipped'  => [
            ['rota_id' => $open, 'reason' => 'full'],
            ['rota_id' => $taken, 'reason' => 'full'],
            ['rota_id' => $past, 'reason' => 'not_found'],
            ['rota_id' => $beyond, 'reason' => 'not_found'],
            ['rota_id' => 202612239, 'reason' => 'not_found'],
            ['rota_id' => 7, 'reason' => 'not_found'],
        ],
    ]);
});

test('a trainee cannot take somebody else off a shift', function () {
    $rota = trainingRota();

    expect($rota->unbook(trainingTrainee(), trainingTakenShift($rota, '2026-12-23'), TRAINING_TODAY))->toBeFalse();
});

test('each trainee has their own bookings, and nothing else is stored', function () {
    $rota = trainingRota();
    $id = trainingOpenShift($rota, '2026-12-24');
    $rota->book(trainingTrainee(42), [$id], TRAINING_TODAY);

    $theirs = array_column($rota->forDate('2026-12-24', trainingTrainee(43, 'Uri V.'), TRAINING_TODAY), null, 'id')[$id];

    expect($theirs)->toMatchArray(['is_open' => true, 'is_mine' => false])
        ->and(array_keys(WpState::$transients))->toBe(['reach_training_shifts_42'])
        ->and(WpState::$transients['reach_training_shifts_42'])->toBe([$id]);
});

test('a shift booked while it was open is still theirs once the day has gone by', function () {
    $rota = trainingRota();
    $id = trainingOpenShift($rota, '2026-12-21');
    $rota->book(trainingTrainee(), [$id], TRAINING_TODAY);

    $later = array_column($rota->forDate('2026-12-21', trainingTrainee(), '2026-12-23'), null, 'id')[$id];

    expect($later)->toMatchArray(['is_mine' => true, 'assignee_id' => 42]);
});

test('unbooking the last shift clears what was stored', function () {
    $rota = trainingRota();
    $id = trainingOpenShift($rota, '2026-12-24');
    $rota->book(trainingTrainee(), [$id], TRAINING_TODAY);
    $rota->unbook(trainingTrainee(), $id, TRAINING_TODAY);

    expect(WpState::$transients)->toBe([]);
});

test('ids carry their date and slot, and nothing else decodes', function () {
    expect(TrainingRota::idFor('2026-12-20', 2))->toBe(202612202)
        ->and(TrainingRota::decode(202612202))->toBe(['2026-12-20', 2])
        ->and(TrainingRota::decode(202612206))->toBeNull()
        ->and(TrainingRota::decode(202602311))->toBeNull()
        ->and(TrainingRota::decode(12))->toBeNull();
});
