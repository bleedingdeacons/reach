<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fixed-window request throttle backed by WordPress transients.
 *
 * Used to cap abusive traffic to the unauthenticated auth endpoints (login,
 * request-reset) per client IP, as a coarse second layer alongside the
 * per-account lockout and per-email reset cooldown. It bounds brute-force
 * and reset-flood volume without being the sole defence.
 *
 * Caveat: the client IP is taken from REMOTE_ADDR only. That is the one
 * value a caller can't spoof, but behind a reverse proxy / CDN it may be the
 * edge's address rather than the visitor's — so limits are set generously to
 * avoid penalising many users who share an edge. Precise per-visitor limiting
 * belongs at the CDN/WAF, not here.
 */
final class RateLimiter
{
    /**
     * Record one hit for $key and report whether the caller is now over the
     * limit for the current window (and should be refused). The first hit of
     * a window seeds the counter; the transient's own TTL expires the window.
     */
    public function overLimit(string $key, int $max, int $windowSeconds): bool
    {
        $windowSeconds = max(1, $windowSeconds);
        $window = (int) floor(time() / $windowSeconds);
        $bucket = 'reach_rl_' . md5($key . '|' . $window);

        // Once over the limit, a refusal costs one read and no write.
        if ((int) get_transient($bucket) >= $max) {
            return true;
        }

        // Keep the counter a little past the window so a burst straddling the
        // boundary is still counted.
        return $this->hit($bucket, $windowSeconds * 2) > $max;
    }

    /**
     * Add one to a counter and return the new count, in a single step.
     *
     * Reading a transient and writing it back loses counts: requests that
     * arrive together all read the same number. Here the object cache, or
     * without one the database, does the adding. It is still an ordinary
     * transient: get_transient() reads it, and WordPress clears it away.
     *
     * Returns 0, which refuses nobody, when the count could not be stored.
     */
    private function hit(string $bucket, int $ttl): int
    {
        if (wp_using_ext_object_cache()) {
            wp_cache_add($bucket, 0, 'transient', $ttl);
            return (int) wp_cache_incr($bucket, 1, 'transient');
        }

        global $wpdb;

        $option = '_transient_' . $bucket;
        $rows = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
            ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)",
            $option
        ));

        // One row: this call created the counter. Two: it added to it.
        if ($rows === 1) {
            add_option('_transient_timeout_' . $bucket, (string) (time() + $ttl), '', false);
            return 1;
        }

        return $rows === false ? 0 : (int) $wpdb->insert_id;
    }

    /**
     * The client IP from REMOTE_ADDR, or 'unknown' when absent/invalid.
     * Deliberately does not trust X-Forwarded-For (spoofable).
     */
    public function clientIp(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
    }
}
