<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use function delete_transient;
use function get_transient;
use function set_transient;

/**
 * The training shifts each trainee has booked.
 *
 * Kept apart from everything real: a transient per trainee, not Trusted's
 * rota or assignments, so nothing booked in training is on the real rota,
 * forwards a call, or is seen by anybody else. It expires on its own a month
 * after the trainee last booked or unbooked, which is longer than the
 * training rota runs ahead ({@see TrainingRota::DAYS_AHEAD}).
 */
final class TrainingBookings
{
    private const PREFIX = 'reach_training_shifts_';
    private const TTL = 30 * 24 * 60 * 60;

    /** @return list<int> The rota ids this trainee has booked. */
    public function for(int $memberId): array
    {
        $stored = get_transient(self::PREFIX . $memberId);
        if (!is_array($stored)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $stored),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /** @param list<int> $rotaIds */
    public function save(int $memberId, array $rotaIds): void
    {
        if ($rotaIds === []) {
            delete_transient(self::PREFIX . $memberId);
            return;
        }

        set_transient(self::PREFIX . $memberId, array_values(array_unique($rotaIds)), self::TTL);
    }
}
