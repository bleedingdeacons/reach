<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use DateTimeImmutable;
use Unity\Members\Interfaces\Member;

/**
 * A made-up helpline rota for trainees to book and unbook shifts on.
 *
 * Answers in the shape of Trusted's member-facing sign-up REST
 * (`trusted/v1/signup/...`), so the shifts page drives it with the same code
 * that drives the real rota.
 *
 * Nothing is stored but the trainee's own bookings ({@see TrainingBookings}).
 * Who else is on each shift is worked out from the date, so every trainee
 * sees the same rota and it is the same each time they look. About half the
 * shifts are taken by the directory's certified responders and the rest are
 * open, never fewer than two a day. Earlier days are all covered; only today
 * and the {@see DAYS_AHEAD} days after it can be booked.
 *
 * A shift's id is its date and its place in the day: 2026-12-20's third
 * shift is 202612202. That needs no table to look it up in, and cannot be
 * confused with a real rota id, which counts up from 1.
 */
final class TrainingRota
{
    /** The day's shifts: start, end, label. */
    public const SHIFTS = [
        ['07:00', '10:00', 'Early'],
        ['10:00', '13:00', 'Morning'],
        ['13:00', '16:00', 'Afternoon'],
        ['16:00', '19:00', 'Teatime'],
        ['19:00', '22:00', 'Evening'],
        ['22:00', '24:00', 'Late'],
    ];

    /** How far ahead shifts can be booked, after today. */
    public const DAYS_AHEAD = 27;

    /** How far back the rota is shown, before today. */
    public const DAYS_BEHIND = 7;

    /** Shifts left open on any bookable day, at the least. */
    private const MIN_OPEN = 2;

    public function __construct(
        private readonly TrainingDirectory $directory,
        private readonly TrainingBookings $bookings,
    ) {
    }

    /**
     * A day's shifts, as Trusted's `openShiftsForDate()` gives them.
     *
     * @return list<array{id:int, date:string, start:string, end:string, label:string, is_open:bool, assignee:string, assignee_id:int, is_mine:bool}>
     */
    public function forDate(string $date, Member $trainee, string $today): array
    {
        if (!$this->isShown($date, $today)) {
            return [];
        }

        $mine = $this->bookings->for($trainee->getId());
        $others = $this->othersFor($date, $date < $today);
        $out = [];

        foreach (self::SHIFTS as $slot => [$start, $end, $label]) {
            $id = self::idFor($date, $slot);
            // Theirs wins: a day gone by is shown fully covered, but a shift
            // they booked while it was open is still theirs.
            $isMine = in_array($id, $mine, true);
            $assignee = $isMine ? $trainee : ($others[$slot] ?? null);

            $out[] = [
                'id'          => $id,
                'date'        => $date,
                'start'       => $start,
                'end'         => $end,
                'label'       => $label,
                'is_open'     => $assignee === null,
                'assignee'    => $assignee?->getAnonymousName() ?? '',
                'assignee_id' => $assignee?->getId() ?? 0,
                'is_mine'     => $isMine,
            ];
        }

        return $out;
    }

    /**
     * Book the trainee onto shifts. As Trusted does, a shift that is taken
     * or does not exist is skipped and reported, not an error.
     *
     * @param list<int> $rotaIds
     * @return array{assigned: list<array{rota_id:int, member_id:int}>, skipped: list<array{rota_id:int, reason:string}>}
     */
    public function book(Member $trainee, array $rotaIds, string $today): array
    {
        $mine = $this->bookings->for($trainee->getId());
        $assigned = [];
        $skipped = [];

        foreach (array_unique($rotaIds) as $id) {
            [$date, $slot] = self::decode($id) ?? [null, null];
            if ($date === null || $slot === null || $date < $today || !$this->isShown($date, $today)) {
                $skipped[] = ['rota_id' => $id, 'reason' => 'not_found'];
                continue;
            }

            if (isset($this->othersFor($date, false)[$slot]) || in_array($id, $mine, true)) {
                $skipped[] = ['rota_id' => $id, 'reason' => 'full'];
                continue;
            }

            $mine[] = $id;
            $assigned[] = ['rota_id' => $id, 'member_id' => $trainee->getId()];
        }

        if ($assigned !== []) {
            $this->bookings->save($trainee->getId(), $this->current($mine, $today));
        }

        return ['assigned' => $assigned, 'skipped' => $skipped];
    }

    /** Take the trainee off a shift. False when they were not on it. */
    public function unbook(Member $trainee, int $rotaId, string $today): bool
    {
        $mine = $this->bookings->for($trainee->getId());
        if (!in_array($rotaId, $mine, true)) {
            return false;
        }

        $left = array_values(array_filter($mine, static fn (int $id): bool => $id !== $rotaId));
        $this->bookings->save($trainee->getId(), $this->current($left, $today));

        return true;
    }

    public static function idFor(string $date, int $slot): int
    {
        return (int) str_replace('-', '', $date) * 10 + $slot;
    }

    /** @return array{0: string, 1: int}|null The date and slot, or null for no such shift. */
    public static function decode(int $id): ?array
    {
        $slot = $id % 10;
        $digits = (string) intdiv($id, 10);
        if ($slot >= count(self::SHIFTS) || preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $digits, $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return [$m[1] . '-' . $m[2] . '-' . $m[3], $slot];
    }

    private function isShown(string $date, string $today): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1 || self::decode(self::idFor($date, 0)) === null) {
            return false;
        }

        return $date >= self::addDays($today, -self::DAYS_BEHIND)
            && $date <= self::addDays($today, self::DAYS_AHEAD);
    }

    /**
     * The responders on a day's shifts, by slot. Worked out from the date
     * alone, so it is the same whoever asks and however often. Every shift
     * on a day gone by is covered.
     *
     * @return array<int, Member>
     */
    private function othersFor(string $date, bool $past): array
    {
        $responders = $this->directory->rotaResponders();
        if ($responders === []) {
            return [];
        }

        $taken = [];
        foreach (array_keys(self::SHIFTS) as $slot) {
            $hash = crc32('reach-training|' . $date . '|' . $slot);
            if ($past || $hash % 100 < 50) {
                $taken[$slot] = $responders[intdiv($hash, 100) % count($responders)];
            }
        }

        // Keep a couple open, so there is always something to book.
        if (!$past) {
            foreach ([1, 4, 0, 5] as $slot) {
                if (count(self::SHIFTS) - count($taken) >= self::MIN_OPEN) {
                    break;
                }
                unset($taken[$slot]);
            }
        }

        return $taken;
    }

    /**
     * Bookings worth keeping: none for a day the rota no longer shows.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function current(array $ids, string $today): array
    {
        $from = self::addDays($today, -self::DAYS_BEHIND);

        return array_values(array_filter(
            $ids,
            static fn (int $id): bool => (self::decode($id)[0] ?? '') >= $from,
        ));
    }

    private static function addDays(string $date, int $days): string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($day === false) {
            return $date;
        }

        return $day->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
