<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Reach\Core\RateLimiter;

/**
 * Unit tests for {@see RateLimiter} — the transient-backed per-key throttle
 * guarding the login and request-reset endpoints.
 */

beforeEach(function () {
    WpState::$transients = [];
});

test('allows up to the limit then refuses', function () {
    $rl = new RateLimiter();

    // First three hits are allowed (under the limit of 3)...
    $this->assertFalse($rl->overLimit('k', 3, 3600));
    $this->assertFalse($rl->overLimit('k', 3, 3600));
    $this->assertFalse($rl->overLimit('k', 3, 3600));
    // ...the fourth is over the limit.
    $this->assertTrue($rl->overLimit('k', 3, 3600));
});

test('counts are independent per key', function () {
    $rl = new RateLimiter();

    $this->assertFalse($rl->overLimit('a', 1, 3600));
    $this->assertTrue($rl->overLimit('a', 1, 3600));
    // A different key has its own budget.
    $this->assertFalse($rl->overLimit('b', 1, 3600));
});

test('client ip falls back to unknown for invalid address', function () {
    $rl = new RateLimiter();

    $prev = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
    $this->assertSame('unknown', $rl->clientIp());

    $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
    $this->assertSame('203.0.113.7', $rl->clientIp());

    if ($prev === null) {
        unset($_SERVER['REMOTE_ADDR']);
    } else {
        $_SERVER['REMOTE_ADDR'] = $prev;
    }
});

describe('without an object cache', function () {
    beforeEach(function () {
        $GLOBALS['no_object_cache'] = true;
        $this->realWpdb = $GLOBALS['wpdb'] ?? null;
        $this->db = new \BleedingDeacons\WpMocks\Doubles\FakeWpdb();
        $GLOBALS['wpdb'] = $this->db;
    });

    afterEach(function () {
        unset($GLOBALS['no_object_cache']);
        $GLOBALS['wpdb'] = $this->realWpdb;
    });

    it('has the database add to the count, and goes by what it answers', function (int $rows, int $count, bool $refused) {
        // Two rows changed means it added to a counter that was there.
        $this->db->queryResult = $rows;
        $this->db->insert_id = $count;

        expect((new RateLimiter())->overLimit('k', 3, 60))->toBe($refused)
            ->and($this->db->queries)->toHaveCount(1)
            ->and($this->db->lastQuery())->toContain("'_transient_reach_rl_", 'LAST_INSERT_ID(option_value + 1)');
    })->with([
        'the first of all' => [1, 977, false],
        'the last allowed' => [2, 3, false],
        // A get_transient() read before others counted would have let this by.
        'one too many'     => [2, 4, true],
    ]);

    it('gives a new counter an end, so that WordPress clears it away', function () {
        (new RateLimiter())->overLimit('k', 3, 60);

        $timeouts = array_filter(WpState::$options, static fn (string $name): bool => str_starts_with($name, '_transient_timeout_reach_rl_'), ARRAY_FILTER_USE_KEY);

        expect($timeouts)->toHaveCount(1)
            ->and((int) reset($timeouts))->toBeGreaterThan(time() + 60);
    });

    it('lets the caller through when the count cannot be stored', function () {
        $this->db->queryResult = false;

        expect((new RateLimiter())->overLimit('k', 1, 60))->toBeFalse();
    });
});
