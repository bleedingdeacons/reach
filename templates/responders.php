<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Rest\RespondersController;

/**
 * Reach "Responders" page: every telephone responder, as links to ring them.
 *
 * Panellists also get a button to add a responder, and on each row one to change
 * the certification. The list itself comes from reach/v1/responders, which
 * decides all of that for itself.
 *
 * Standalone shell, same conventions as find.php. PageRouter bounces an
 * unauthenticated visitor to sign-in before reaching here.
 *
 * @var \Reach\Session\Session|null $session
 * @var string $sessionToken
 * @var bool $isPanellist
 */

$email         = $session !== null ? $session->email : '';
$respondersUrl = esc_url_raw(rest_url('reach/v1/responders'));
$signOutUrl    = esc_url_raw(rest_url('reach/v1/oauth/signout'));
$signInUrl     = esc_url_raw(home_url('/reach/signin'));
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Responders &mdash; Reach</title>
    <link rel="stylesheet" href="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/css/reach.css'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>">
    <script>try{var s=localStorage.getItem('reach.textSize');if(s==='large'||s==='xlarge')document.documentElement.setAttribute('data-reach-text',s);}catch(e){}</script>
</head>
<body class="reach-page reach-responders">
    <main class="reach-card">
        <header class="reach-header">
            <a class="reach-back" href="<?php echo esc_url(home_url('/reach/home')); ?>" aria-label="Back to menu">&lt;</a>
            <h1 class="reach-title">Responders</h1>
        </header>
        <?php if ($isTraining ?? false) : ?>
            <?php $trainingHint = 'Their numbers ring nobody.'; require REACH_PLUGIN_DIR . 'templates/partials/training-banner.php'; ?>
        <?php endif; ?>

        <?php if ($isPanellist) : ?>
            <a class="reach-btn reach-btn--primary" href="<?php echo esc_url(home_url('/reach/responders/new')); ?>">
                <span>Add a responder</span>
            </a>
        <?php endif; ?>

        <div class="reach-namefilter">
            <label class="reach-label" for="reach-responders-name">Find by name</label>
            <input type="search" id="reach-responders-name" class="reach-input" autocomplete="off" autocapitalize="off" spellcheck="false" aria-controls="reach-responders-list">
        </div>

        <div class="reach-distance" id="reach-responders-filter" role="group" aria-label="Which responders to show">
            <div class="reach-distance__buttons">
                <button type="button" class="reach-btn--distance is-active" data-filter="all" aria-pressed="true">All</button>
                <button type="button" class="reach-btn--distance" data-filter="mine" aria-pressed="false">Assigned to me</button>
            </div>
        </div>

        <div id="reach-responders-status" class="reach-status" role="status" aria-live="polite">Loading&hellip;</div>
        <ul id="reach-responders-list" class="reach-results"></ul>

        <?php require REACH_PLUGIN_DIR . 'templates/partials/footer.php'; ?>
    </main>

    <?php if ($isPanellist) : ?>
        <dialog class="reach-dialog" id="reach-certify" aria-labelledby="reach-certify-title">
            <form class="reach-dialog__form" id="reach-certify-form" method="dialog">
                <h2 class="reach-dialog__title" id="reach-certify-title">Change certification</h2>
                <p class="reach-dialog__lead" id="reach-certify-name"></p>
                <fieldset class="reach-fieldset">
                    <legend class="reach-label">Certification</legend>
                    <?php foreach (RespondersController::CERTIFICATIONS as $level) : ?>
                        <label class="reach-check">
                            <input type="radio" name="certification" value="<?php echo esc_attr($level->value); ?>">
                            <?php echo esc_html($level->label()); ?>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <p class="reach-hint" id="reach-certify-blocked" hidden>They cannot be certified until they have accepted the privacy policy. They are asked to when they sign in, which they can do once they are In Training.</p>
                <p class="reach-hint" id="reach-certify-no-return" hidden>Somebody who is certified cannot go back to In Training.</p>
                <div class="reach-notice" id="reach-certify-warning" role="alert" hidden>
                    <p class="reach-notice__title">Before you save</p>
                    <p class="reach-notice__body" id="reach-certify-warning-text"></p>
                </div>
                <div class="reach-dialog__status" id="reach-certify-status" role="status" aria-live="polite"></div>
                <div class="reach-dialog__actions">
                    <button type="button" class="reach-btn reach-btn--ghost" id="reach-certify-cancel">Cancel</button>
                    <button type="submit" class="reach-btn reach-btn--primary" id="reach-certify-save">
                        <span class="reach-btn__label">Save</span>
                        <span class="reach-btn__spinner" aria-hidden="true"></span>
                    </button>
                </div>
            </form>
        </dialog>
    <?php endif; ?>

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
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/responders.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/textsize.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
</body>
</html>
