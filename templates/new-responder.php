<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reach "Add a responder" page, for responder panellists.
 *
 * Standalone shell, same conventions as request.php. Unlike that page it
 * keeps no draft on the device: what is typed here is somebody else's
 * contact details.
 *
 * @var \Reach\Session\Session|null $session
 * @var string $sessionToken
 * @var bool $isPanellist
 */

$email         = $session !== null ? $session->email : '';
$respondersUrl = esc_url_raw(rest_url('reach/v1/responders'));
$signOutUrl    = esc_url_raw(rest_url('reach/v1/oauth/signout'));
$signInUrl     = esc_url_raw(home_url('/reach/signin'));
$listUrl       = home_url('/reach/responders');
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Add a responder &mdash; Reach</title>
    <link rel="stylesheet" href="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/css/reach.css'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>">
    <script>try{var s=localStorage.getItem('reach.textSize');if(s==='large'||s==='xlarge')document.documentElement.setAttribute('data-reach-text',s);}catch(e){}</script>
</head>
<body class="reach-page reach-new-responder">
    <main class="reach-card">
        <header class="reach-header">
            <a class="reach-back" href="<?php echo esc_url($listUrl); ?>" aria-label="Back to responders">&lt;</a>
            <h1 class="reach-title">Add a responder</h1>
        </header>

        <?php if (!$isPanellist) : ?>
            <div class="reach-notice" role="alert">
                <p class="reach-notice__title">This page is for responder panellists</p>
                <p class="reach-notice__body">Ask a panellist to add the new responder for you.</p>
            </div>
        <?php else : ?>
            <p class="reach-subtitle">You will be their panellist. We will email them the privacy policy to accept.</p>

            <form id="reach-new-form" class="reach-form" novalidate>
                <label class="reach-label" for="reach-new-name">Anonymous name</label>
                <input type="text" id="reach-new-name" name="name" class="reach-input" maxlength="100" autocomplete="off" aria-describedby="reach-new-name-error" required>
                <p class="reach-field-error" id="reach-new-name-error"></p>

                <label class="reach-label" for="reach-new-email">Email</label>
                <input type="email" id="reach-new-email" name="email" class="reach-input" maxlength="254" autocomplete="off" aria-describedby="reach-new-email-error" required>
                <p class="reach-field-error" id="reach-new-email-error"></p>

                <label class="reach-label" for="reach-new-mobile">Mobile number</label>
                <input type="tel" id="reach-new-mobile" name="mobile" class="reach-input" autocomplete="off" aria-describedby="reach-new-mobile-error" required>
                <p class="reach-field-error" id="reach-new-mobile-error"></p>

                <label class="reach-label" for="reach-new-landline">Landline number <span class="reach-dialog__optional">(optional)</span></label>
                <input type="tel" id="reach-new-landline" name="landline" class="reach-input" autocomplete="off" aria-describedby="reach-new-landline-error">
                <p class="reach-field-error" id="reach-new-landline-error"></p>

                <fieldset class="reach-fieldset">
                    <legend class="reach-label">Which number should we ring?</legend>
                    <label class="reach-check"><input type="radio" name="preferred_contact" value="Mobile" checked> Mobile</label>
                    <label class="reach-check"><input type="radio" name="preferred_contact" value="Landline"> Landline</label>
                </fieldset>

                <button type="submit" class="reach-btn reach-btn--primary" id="reach-new-save">
                    <span class="reach-btn__label">Add responder</span>
                    <span class="reach-btn__spinner" aria-hidden="true"></span>
                </button>
            </form>

            <div id="reach-new-status" class="reach-status" role="status" aria-live="polite"></div>

            <div id="reach-new-done" hidden>
                <div class="reach-notice" id="reach-new-result" role="status" tabindex="-1">
                    <p class="reach-notice__title" id="reach-new-result-title"></p>
                    <p class="reach-notice__body" id="reach-new-result-body"></p>
                </div>
                <div class="reach-buttons">
                    <a class="reach-btn reach-btn--primary" href="<?php echo esc_url($listUrl); ?>"><span>Back to responders</span></a>
                    <button type="button" class="reach-btn" id="reach-new-another"><span>Add another</span></button>
                </div>
            </div>
        <?php endif; ?>

        <footer class="reach-footer">
            <div class="reach-footer__who"><?php echo esc_html($email); ?></div>
            <button type="button" class="reach-signout" id="reach-signout">Sign out</button>
        </footer>
    </main>

    <?php $reachBuild = \Reach\Plugin::buildDate(); ?>
    <p class="reach-buildstamp">v<?php echo esc_html(REACH_VERSION); ?><?php if ($reachBuild !== '') : ?> &middot; Build <?php echo esc_html($reachBuild); ?><?php endif; ?></p>

    <script>
        window.REACH_CONFIG = {
            respondersUrl: <?php echo wp_json_encode($respondersUrl); ?>,
            signOutUrl: <?php echo wp_json_encode($signOutUrl); ?>,
            signInUrl: <?php echo wp_json_encode($signInUrl); ?>,
            sessionToken: <?php echo wp_json_encode($sessionToken); ?>
        };
    </script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/signout.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/new-responder.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/textsize.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
</body>
</html>
