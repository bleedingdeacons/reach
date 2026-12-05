<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Functions;
use Reach\Core\Schema;
use Reach\Core\Settings;
use Reach\Tests\Fixtures\WpdbStub;

/**
 * Tables have to exist on sites that *update* Reach, not only on sites
 * that activate it.
 *
 * The activation hook was the only thing creating them, and WordPress
 * does not fire it when a plugin is updated in place - which is how these
 * sites take releases. A version that added a table therefore shipped
 * code expecting a table nobody had created.
 *
 * Version 10 also runs a one-off step: removing what Hand, the handset app
 * whose server side moved to Sentinel, left behind.
 */

beforeEach(function () {
    WpState::$options = [];

    // ensureInstalled() reaches for the global $wpdb and runs each
    // installer. The SQL they emit is pinned by the repository tests;
    // what matters here is only whether they are reached at all.
    // dbDelta is already a no-op from the shared bootstrap stubs.
    $GLOBALS['wpdb'] = new WpdbStub();
});

afterEach(function () {
    unset($GLOBALS['wpdb']);
});

test('installs when no version has ever been recorded', function () {
    Schema::ensureInstalled();

    $this->assertSame(Schema::VERSION, (int) get_option(Schema::OPTION, 0));
});

test('installs when the stored version is behind', function () {
    // The case that matters: a site that has had Reach for a while and
    // has just taken a release which added a table.
    update_option(Schema::OPTION, Schema::VERSION - 1, true);

    Schema::ensureInstalled();

    $this->assertSame(Schema::VERSION, (int) get_option(Schema::OPTION, 0));
});

test('does nothing when already current', function () {
    update_option(Schema::OPTION, Schema::VERSION, true);

    Schema::ensureInstalled();

    $this->assertSame(Schema::VERSION, (int) get_option(Schema::OPTION, 0));
});

test('ahead is left alone', function () {
    // A downgrade must not drag the recorded version backwards: the
    // tables on disk are still the newer shape, and claiming otherwise
    // would make the next upgrade skip its dbDelta.
    update_option(Schema::OPTION, Schema::VERSION + 5, true);

    Schema::ensureInstalled();

    $this->assertSame(Schema::VERSION + 5, (int) get_option(Schema::OPTION, 0));
});

test('mark installed records the current version', function () {
    Schema::markInstalled($GLOBALS['wpdb']);

    $this->assertSame(Schema::VERSION, (int) get_option(Schema::OPTION, 0));
});

// --- removing Hand (schema 10) ----------------------------------------

/** The DROP statements a run emitted, in order. */
function dropsIn(WpdbStub $wpdb): array
{
    return array_values(array_filter(
        $wpdb->queries,
        static fn(string $sql) => str_starts_with($sql, 'DROP TABLE'),
    ));
}

test('upgrading from 9 drops every Hand table', function () {
    update_option(Schema::OPTION, 9, true);

    Schema::ensureInstalled();

    $this->assertSame([
        'DROP TABLE IF EXISTS `wp_reach_alert_replies`',
        'DROP TABLE IF EXISTS `wp_reach_alert_contacts`',
        'DROP TABLE IF EXISTS `wp_reach_alert_acks`',
        'DROP TABLE IF EXISTS `wp_reach_alerts`',
        'DROP TABLE IF EXISTS `wp_reach_devices`',
    ], dropsIn($GLOBALS['wpdb']));
    $this->assertSame(10, (int) get_option(Schema::OPTION, 0));
});

test('the website tables are never dropped', function () {
    update_option(Schema::OPTION, 2, true);

    Schema::ensureInstalled();

    foreach (dropsIn($GLOBALS['wpdb']) as $sql) {
        $this->assertStringNotContainsString('call_attempts', $sql);
        $this->assertStringNotContainsString('call_requests', $sql);
    }
});

test('upgrading clears Hand settings and keeps the rest', function () {
    update_option(Schema::OPTION, 9, true);
    update_option(Settings::OPTION_SECRETS, [
        'fcm_service_account'   => 'sealed-key-file',
        'client_secret_google'  => 'sealed-secret',
    ], false);
    update_option(Settings::OPTION_PUBLIC, [
        'apns_critical'      => true,
        'client_id_google'   => 'reach-client',
        'call_request_email' => 'office@example.org',
    ], false);

    Schema::ensureInstalled();

    $this->assertSame(['client_secret_google' => 'sealed-secret'], get_option(Settings::OPTION_SECRETS));
    $this->assertSame([
        'client_id_google'   => 'reach-client',
        'call_request_email' => 'office@example.org',
    ], get_option(Settings::OPTION_PUBLIC));
});

test('upgrading takes Hand capabilities back and leaves the others', function () {
    $admin = new \WP_Role('administrator', [
        'manage_options'       => true,
        'reach_send_alerts'    => true,
        'reach_manage_devices' => true,
    ]);
    Functions\when('get_role')->justReturn($admin);
    update_option(Schema::OPTION, 9, true);

    Schema::ensureInstalled();

    $this->assertSame(['manage_options' => true], $admin->capabilities);
});

test('a current site is not touched', function () {
    update_option(Schema::OPTION, Schema::VERSION, true);
    update_option(Settings::OPTION_SECRETS, ['fcm_service_account' => 'x'], false);

    Schema::ensureInstalled();

    $this->assertSame([], dropsIn($GLOBALS['wpdb']));
    $this->assertSame(['fcm_service_account' => 'x'], get_option(Settings::OPTION_SECRETS));
});

test('a fresh install has nothing of Hand to remove', function () {
    Schema::ensureInstalled();

    $this->assertSame([], dropsIn($GLOBALS['wpdb']));
});

test('activation over an older schema still removes Hand', function () {
    // A site deactivated across the upgrade and reactivated afterwards
    // reaches the new version through the activation hook, which marks
    // the schema current. That must not skip the removal.
    update_option(Schema::OPTION, 9, true);

    Schema::markInstalled($GLOBALS['wpdb']);

    $this->assertCount(5, dropsIn($GLOBALS['wpdb']));
    $this->assertSame(Schema::VERSION, (int) get_option(Schema::OPTION, 0));
});
