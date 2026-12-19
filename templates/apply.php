<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reach "Apply" page: ask to become a telephone responder.
 *
 * Public, reached from the sign-in page, and from the menu once signed in.
 * Same conventions as new-responder.php, and like it keeps no draft on the
 * device.
 *
 * @var \Reach\Session\Session|null $session
 * @var array<int, string> $groups Group name by ID, in name order.
 */

$applyUrl  = esc_url_raw(rest_url('reach/v1/applications'));
// Back to whichever page they came from.
$backUrl   = home_url($session !== null ? '/reach/home' : '/reach/signin');
$backLabel = $session !== null ? 'Back to menu' : 'Back to sign in';
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Apply &mdash; Reach</title>
    <link rel="stylesheet" href="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/css/reach.css'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>">
    <script>try{var s=localStorage.getItem('reach.textSize');if(s==='large'||s==='xlarge')document.documentElement.setAttribute('data-reach-text',s);}catch(e){}</script>
</head>
<body class="reach-page reach-apply">
    <main class="reach-card">
        <header class="reach-header">
            <a class="reach-back" href="<?php echo esc_url($backUrl); ?>" aria-label="<?php echo esc_attr($backLabel); ?>">&lt;</a>
            <h1 class="reach-title">Apply</h1>
        </header>

        <form id="reach-apply-form" class="reach-form" novalidate>
            <p class="reach-subtitle">Apply to be a telephone responder. Please fill in every box.</p>

            <label class="reach-label" for="reach-apply-name">Anonymous name</label>
            <input type="text" id="reach-apply-name" name="name" class="reach-input" maxlength="100" autocomplete="off" aria-describedby="reach-apply-name-error" required>
            <p class="reach-field-error" id="reach-apply-name-error"></p>

            <label class="reach-label" for="reach-apply-mobile">Mobile number</label>
            <input type="tel" id="reach-apply-mobile" name="mobile" class="reach-input" autocomplete="tel" aria-describedby="reach-apply-mobile-error" required>
            <p class="reach-field-error" id="reach-apply-mobile-error"></p>

            <label class="reach-label" for="reach-apply-email">Email</label>
            <input type="email" id="reach-apply-email" name="email" class="reach-input" maxlength="254" autocomplete="email" autocapitalize="none" spellcheck="false" aria-describedby="reach-apply-email-error" required>
            <p class="reach-field-error" id="reach-apply-email-error"></p>

            <label class="reach-label" for="reach-apply-group">Home group</label>
            <select id="reach-apply-group" name="group" class="reach-input reach-select" aria-describedby="reach-apply-group-error" required>
                <option value="">Choose your group</option>
                <?php foreach ($groups as $groupId => $groupName) : ?>
                    <option value="<?php echo esc_attr((string) $groupId); ?>"><?php echo esc_html($groupName); ?></option>
                <?php endforeach; ?>
            </select>
            <p class="reach-field-error" id="reach-apply-group-error"></p>

            <button type="submit" class="reach-btn reach-btn--primary" id="reach-apply-submit">
                <span class="reach-btn__label">Apply</span>
                <span class="reach-btn__spinner" aria-hidden="true"></span>
            </button>
        </form>

        <div id="reach-apply-status" class="reach-status" role="status" aria-live="polite"></div>

        <div id="reach-apply-done" hidden>
            <?php // Worded to be true for everyone: it must not say who was already a member. ?>
            <div class="reach-notice reach-notice--success" id="reach-apply-result" role="status" tabindex="-1">
                <p class="reach-notice__title">Thank you, we have your application</p>
                <p class="reach-notice__body">If you were already on our records, your details there have not been changed.</p>
            </div>
            <a class="reach-btn" href="<?php echo esc_url($backUrl); ?>"><span><?php echo esc_html($backLabel); ?></span></a>
        </div>
    </main>

    <?php $reachBuild = \Reach\Plugin::buildDate(); ?>
    <p class="reach-buildstamp">v<?php echo esc_html(REACH_VERSION); ?><?php if ($reachBuild !== '') : ?> &middot; Build <?php echo esc_html($reachBuild); ?><?php endif; ?></p>

    <script>
        window.REACH_APPLY = {
            applyUrl: <?php echo wp_json_encode($applyUrl); ?>
        };
    </script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/apply.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/textsize.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
</body>
</html>
