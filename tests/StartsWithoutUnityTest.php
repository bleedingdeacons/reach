<?php

declare(strict_types=1);

namespace Reach\Tests;

use Unity\Testing\UnityAbsent;

/*
 * Reach with no Unity: switched off, or on with its kill switch set, as it
 * is for a moment in every deploy of Unity. Reach logs through Unity's
 * HasLogger, so none of its classes that do can be loaded then, and its main
 * file must not reach one. Each case runs in a process of its own.
 */

// No covers(): nothing here runs in this process.

it('starts without Unity', function (bool $admin) {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reach.php', admin: $admin, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
})->with(['a page' => false, 'an admin page' => true]);

it('can be deactivated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reach.php', 'deactivate', admin: true, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([])
        ->and($run->cleared)->toBe(['reach_purge_call_requests', 'reach_purge_alerts']);
});

it('refuses to be activated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reach.php', 'activate', admin: true, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->refused)->toContain('Unity')
        ->and($run->loggers)->toBe([]);
});
