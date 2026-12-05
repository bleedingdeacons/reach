<?php

declare(strict_types=1);

namespace Reach\Core;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\CallAttempts\WpdbCallAttemptRepository;
use Reach\CallRequests\WpdbCallRequestRepository;
use Reach\Logger\HasLogger;
use WP_Role;
use wpdb;

/**
 * Owns every table Reach creates, and makes sure they exist.
 *
 * <b>Why this is not just the activation hook.</b> It used to be. That
 * works exactly once — the first time a site activates the plugin — and
 * then quietly stops being true. A site that *updates* Reach never runs
 * `register_activation_hook`: WordPress fires it on activation, and an
 * update over the top of an active plugin is not an activation. Neither
 * is a `GitHub Plugin URI` auto-update, which is how these sites take
 * new versions.
 *
 * So a release that adds a table shipped a plugin whose code expected a
 * table that was never created. That is not hypothetical — the tables
 * for Hand, the handset app Reach used to serve, went out that way, and
 * the failure was ugly: `$wpdb->insert()` reports a missing table by
 * returning false rather than raising, nothing checked, and the app
 * failed with nothing anywhere saying why.
 *
 * The fix is the ordinary WordPress one: keep a schema version in an
 * option, compare it on load, and run dbDelta when it has moved.
 * dbDelta is idempotent and diffs against the live schema, so running it
 * again costs one query when nothing has changed.
 *
 * <b>Bump {@see VERSION} whenever a table is added or a column
 * changes.</b> Nothing detects that for you; an unbumped version means
 * the change reaches new installs and silently skips every existing one.
 */
final class Schema
{
    use HasLogger;

    /**
     * Schema version. Bump on any change to a CREATE TABLE above.
     *
     * 10 — removed Hand. Its server side moved to Sentinel's Monitor
     *     module, which copied none of Reach's data, so the five Hand
     *     tables are dropped, its two settings cleared and its two
     *     capabilities taken back. See {@see removeHand()}.
     * 9 — added alerts.sender_email, so an alert raised from a handset
     *     records the responder behind it and a reply has somewhere to
     *     go, and the alert_replies table those replies are kept in.
     *     Neither needs a backfill: empty is what every existing row
     *     means, nothing having been able to raise one from a handset
     *     until now.
     * 8 — added alerts.level and alerts.response. The first is how loud
     *     an alert is and what colour Hand paints its card (red, yellow,
     *     blue); the second is whether the first responder to acknowledge
     *     takes it on and the rest are cleared, or everybody reads and
     *     closes their own copy. Neither needs a backfill: response
     *     defaults to 'first', which is the only thing an existing row
     *     could have meant, and level defaults to empty, which the
     *     repository reads as "ask the priority this row was written
     *     with" rather than as a level of its own.
     * 7 — added alerts.message_uuid, so the several rows one send can
     *     raise are recognisably one message, and
     *     alerts.exclude_device_id, so the notice announcing an
     *     acknowledgement can reach everybody the message went to except
     *     the handset that made it.
     * 6 — added devices.lock_screen, so a handset that has been set to
     *     display alert text on its lock screen can say so. Not a fault
     *     the handset can fix on its own — it is its owner's setting —
     *     which is exactly why the intergroup needs to be able to see it.
     * 5 — added devices.key_fault_at, so a handset that cannot read its
     *     own alerts can say so and the admin list can show which one.
     * 4 — added devices.payload_key, the per-handset secret alert
     *     payloads will be encrypted to. Written at enrolment from this
     *     version on; nothing reads it yet.
     * 3 — added alerts.target_device_id, so an alert can be addressed to
     *     one handset rather than to a responder or to everyone.
     * 2 — added the Hand tables: devices, alerts, alert acknowledgements
     *     and alert contacts.
     *
     * 2 to 9 describe tables that no longer exist; they are kept because
     * they are what an older site's stored version means.
     * 1 — everything before schema versioning existed.
     */
    public const VERSION = 10;

    public const OPTION = 'reach_schema_version';

    /**
     * The tables Hand kept, without the site prefix. Written out rather
     * than taken from the repositories that created them: those went with
     * Hand, and this list has to outlive them.
     */
    public const HAND_TABLES = [
        'reach_alert_replies',
        'reach_alert_contacts',
        'reach_alert_acks',
        'reach_alerts',
        'reach_devices',
    ];

    /** The capabilities Hand's admin screens were gated on. */
    public const HAND_CAPABILITIES = ['reach_send_alerts', 'reach_manage_devices'];

    /**
     * Hand's keys in the settings option rows: the Firebase service
     * account in the encrypted row, the iOS critical-alerts switch in the
     * public one.
     */
    private const HAND_SETTINGS = [
        Settings::OPTION_SECRETS => 'fcm_service_account',
        Settings::OPTION_PUBLIC  => 'apns_critical',
    ];

    protected static function logChannel(): string
    {
        return 'reach';
    }

    /**
     * Create or upgrade every table if the stored version is behind.
     *
     * Cheap on the common path: one option read and nothing else. Safe to
     * call on every request, and called from {@see \Reach\Plugin::init()}
     * so an updated site repairs itself on its next page load rather than
     * waiting for someone to think of reactivating the plugin.
     */
    public static function ensureInstalled(): void
    {
        $installed = (int) get_option(self::OPTION, 0);
        if ($installed >= self::VERSION) {
            return;
        }

        global $wpdb;

        // Guarded rather than assumed. This runs from Plugin::init(), and
        // a TypeError there would take the whole site down - a far worse
        // outcome than a schema install that waits for the next request.
        // In a real WordPress load $wpdb is always present; this is about
        // what happens when it is not.
        if (!$wpdb instanceof wpdb) {
            self::logWarning('Schema install skipped: $wpdb is not available yet');
            return;
        }

        self::install($wpdb);
        self::migrate($wpdb, $installed);

        update_option(self::OPTION, self::VERSION, true);

        self::logInfo('Schema installed or upgraded', [
            'from' => $installed,
            'to'   => self::VERSION,
        ]);
    }

    /**
     * Record the schema as current without running the installers.
     *
     * For the activation hook, which has just called {@see install()}
     * directly. Without this the option would still say "behind" and the
     * next page load would run every dbDelta again — harmless, since they
     * are idempotent, but a pointless round of queries on the one request
     * that has certainly just done them.
     *
     * It still runs the one-off steps for the versions it skips: a site
     * reactivated after it was deactivated across an upgrade must not be
     * recorded as current with Hand's data still in it.
     */
    public static function markInstalled(wpdb $wpdb): void
    {
        self::migrate($wpdb, (int) get_option(self::OPTION, 0));
        update_option(self::OPTION, self::VERSION, true);
    }

    /**
     * The one-off steps a version needs beyond the installers' dbDelta,
     * run once on the way from $from to {@see VERSION}.
     */
    private static function migrate(wpdb $wpdb, int $from): void
    {
        // A fresh install has nothing of Hand's to remove.
        if ($from > 0 && $from < 10) {
            self::removeHand($wpdb);
        }
    }

    /**
     * Take out everything Hand left behind: its tables, its settings and
     * its capabilities.
     *
     * Deliberately destructive. The tables hold personal data — which
     * handset belongs to whom, callers' contact details carried on alerts —
     * that nothing reads any more, and Sentinel's Monitor module, which
     * replaced Hand, started from empty tables of its own.
     *
     * Each part is idempotent, so a run interrupted halfway is finished
     * by the next one.
     */
    public static function removeHand(wpdb $wpdb): void
    {
        foreach (self::HAND_TABLES as $table) {
            // The name is a constant above plus the site prefix; there is
            // nothing to bind, and a table name cannot be a placeholder.
            $wpdb->query('DROP TABLE IF EXISTS `' . $wpdb->prefix . $table . '`');
        }

        foreach (self::HAND_SETTINGS as $option => $key) {
            $all = get_option($option, []);
            if (is_array($all) && array_key_exists($key, $all)) {
                unset($all[$key]);
                update_option($option, $all, false);
            }
        }

        foreach (self::roles() as $role) {
            foreach (self::HAND_CAPABILITIES as $capability) {
                if ($role->has_cap($capability)) {
                    $role->remove_cap($capability);
                }
            }
        }

        self::logInfo('Removed Hand: tables dropped, settings cleared, capabilities taken back');
    }

    /**
     * Every role on the site. Hand granted its capabilities to
     * administrators only, but a role editor could have handed them on.
     *
     * @return list<WP_Role>
     */
    private static function roles(): array
    {
        if (function_exists('wp_roles')) {
            return array_values(array_filter(
                wp_roles()->role_objects,
                static fn($role) => $role instanceof WP_Role,
            ));
        }

        $admin = get_role('administrator');
        return $admin instanceof WP_Role ? [$admin] : [];
    }

    /**
     * Run every table's installer. Each is an idempotent dbDelta, so this
     * is safe to call repeatedly and is what the activation hook uses too.
     */
    public static function install(wpdb $wpdb): void
    {
        WpdbCallAttemptRepository::install($wpdb);
        WpdbCallRequestRepository::install($wpdb);
        // Password credentials are not here: the table is Unity's, and
        // Unity installs it on its own version change. See
        // Unity\Auth\WpdbPasswordCredentialRepository.
    }
}
