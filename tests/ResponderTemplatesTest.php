<?php

declare(strict_types=1);

namespace Reach\Tests;

/**
 * What the responder pages offer, by who is looking. The endpoints enforce the
 * same rules; see RespondersControllerTest.
 */

function renderResponderPage(string $template, bool $isPanellist): string
{
    defined('REACH_PLUGIN_URL') || define('REACH_PLUGIN_URL', 'https://example.test/wp-content/plugins/reach/');
    defined('REACH_VERSION') || define('REACH_VERSION', '0.0.0-test');

    $session = null;
    $sessionToken = 'token';
    ob_start();
    try {
        require dirname(__DIR__) . '/templates/' . $template . '.php';
    } finally {
        $html = (string) ob_get_clean();
    }

    return $html;
}

test('the menu offers Responders to everyone', function () {
    expect(renderResponderPage('home', false))->toContain('/reach/responders"', '<span>Responders</span>');
});

test('the menu ends with Recommend', function () {
    $html = renderResponderPage('home', false);
    preg_match('~<nav class="reach-menu">.*</nav>~s', $html, $menu);
    preg_match_all('~<a [^>]*href="([^"]*)"~', $menu[0], $links);

    expect(end($links[1]))->toEndWith('/reach/apply')
        ->and($menu[0])->toContain('<span>Recommend</span>');
});

test('only a panellist is offered the buttons to add and certify', function () {
    expect(renderResponderPage('responders', true))
        ->toContain('/reach/responders/new"', 'id="reach-certify"', 'value="In Training"', 'value="Suspended"')
        ->and(renderResponderPage('responders', false))
        ->toContain('id="reach-responders-list"', 'Assigned to me')
        ->not->toContain('/reach/responders/new"')
        ->not->toContain('id="reach-certify"');
});

test('only a panellist gets the form to add a responder', function () {
    expect(renderResponderPage('new-responder', true))->toContain('id="reach-new-form"')
        ->and(renderResponderPage('new-responder', false))
        ->toContain('This page is for responder panellists')
        ->not->toContain('id="reach-new-form"');
});
