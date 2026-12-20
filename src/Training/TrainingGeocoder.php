<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Geocoding\Coordinates;
use Reach\Geocoding\Geocoder;

/**
 * Geocoding for training searches.
 *
 * The training areas ({@see TrainingDirectory::places()}) are answered from
 * the directory, so a training search costs no more lookups than a real one
 * and a postcodes.io outage cannot empty it. Anything else — the place the
 * trainee typed — goes to the real geocoder, so they can search as they
 * would on a call.
 */
final class TrainingGeocoder implements Geocoder
{
    /** @var array<string, Coordinates> Keyed by lower-case name. */
    private readonly array $places;

    /** @param array<string, Coordinates> $places */
    public function __construct(
        private readonly Geocoder $live,
        array $places,
    ) {
        $keyed = [];
        foreach ($places as $name => $coordinates) {
            $keyed[self::key($name)] = $coordinates;
        }
        $this->places = $keyed;
    }

    public function geocode(string $area): ?Coordinates
    {
        return $this->places[self::key($area)] ?? $this->live->geocode($area);
    }

    private static function key(string $area): string
    {
        return strtolower((string) preg_replace('/\s+/', ' ', trim($area)));
    }
}
