<?php

declare(strict_types=1);

namespace Reach\Tests;

use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Functions;

/**
 * The sign-in page's Apple flow, as rendered.
 *
 * Apple refuses a return URL its Services ID does not list, so the one
 * the page hands AppleID.auth.init() has to be this site's own sign-in
 * URL. It used to be built from window.location.origin, which on a
 * WordPress installed in a subdirectory (the /amber test bed) pointed
 * at another site's page.
 */

/** Render templates/signin.php for an iPhone visitor with Apple configured. */
function renderSigninForIphone(bool $isSuspended = false): string
{
    // Defined by reach.php in production, which a unit test never loads.
    defined('REACH_PLUGIN_URL') || define('REACH_PLUGIN_URL', 'https://example.test/wp-content/plugins/reach/');
    defined('REACH_VERSION') || define('REACH_VERSION', '0.0.0-test');

    WpState::$options['reach_settings'] = ['client_id_apple' => 'org.example.reach.web'];
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15';

    ob_start();
    try {
        require dirname(__DIR__) . '/templates/signin.php';
    } finally {
        $html = (string) ob_get_clean();
        unset($_SERVER['HTTP_USER_AGENT']);
    }

    return $html;
}

test('a refused suspended member gets the reason and no sign-in controls', function () {
    $_GET['reach_error'] = 'suspended';
    try {
        $html = renderSigninForIphone();
    } finally {
        unset($_GET['reach_error']);
    }

    expect($html)->toContain('Your certification is suspended', 'reach-back')
        ->not->toContain('id="reach-login-form"');
});

test('a member suspended while signed in is told, and can still sign in as somebody else', function () {
    expect(renderSigninForIphone(isSuspended: true))
        ->toContain('Your certification is suspended', 'id="reach-login-form"');
});

test('nobody else is told anything about a suspension', function () {
    expect(renderSigninForIphone())->not->toContain('suspended');
});

test('the sign-in page has an Apply button leading to the form', function () {
    expect(renderSigninForIphone())
        ->toContain('id="reach-apply-link"', '/reach/apply"');
});

test('apple returns to the site\'s own sign-in url, subdirectory included', function () {
    Functions\when('home_url')->alias(
        static fn (string $path = ''): string => 'https://example.test/amber/' . ltrim($path, '/')
    );

    $html = renderSigninForIphone();

    $this->assertStringContainsString('Continue with Apple', $html);
    $this->assertStringContainsString('redirectURI: signinUrl', $html);
    $this->assertStringContainsString('var signinUrl = "https:\/\/example.test\/amber\/reach\/signin"', $html);
    $this->assertStringNotContainsString('window.location.origin', $html);
});
