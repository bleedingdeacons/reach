<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Responders\PrivacyInvitations;

/**
 * Reach "Privacy policy" page: where the emailed link leads.
 *
 * Public, as the responder usually cannot sign in yet. Opening it changes
 * nothing, because mail scanners open links too; only the button records
 * acceptance. It does not say whose link it is.
 *
 * @var PrivacyInvitations $invitations
 */

$token  = isset($_GET['token']) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : '';
$valid  = $invitations->memberFor($token) !== null;
$policy = $valid ? $invitations->policy() : null;
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <?php // The address holds the token, so links in the policy must not pass it on. ?>
    <meta name="referrer" content="no-referrer">
    <title>Privacy policy &mdash; Reach</title>
    <link rel="stylesheet" href="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/css/reach.css'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>">
    <script>try{var s=localStorage.getItem('reach.textSize');if(s==='large'||s==='xlarge')document.documentElement.setAttribute('data-reach-text',s);}catch(e){}</script>
</head>
<body class="reach-page reach-privacy">
    <main class="reach-card">
        <header class="reach-header">
            <h1 class="reach-title">Privacy policy</h1>
        </header>

        <?php if (!$valid) : ?>
            <div class="reach-notice" role="alert">
                <p class="reach-notice__title">This link has been used or has expired</p>
                <p class="reach-notice__body">If you have already accepted, there is nothing more to do. Otherwise, ask your mentor to send you a new link.</p>
            </div>
        <?php elseif ($policy === null) : ?>
            <div class="reach-notice" role="alert">
                <p class="reach-notice__title">There is no policy to show at the moment</p>
                <p class="reach-notice__body">Please try this link again later.</p>
            </div>
        <?php else : ?>
            <p class="reach-subtitle">Version <?php echo esc_html($policy->getVersion()); ?>. Please read this, then press the button at the end.</p>

            <div class="reach-policy"><?php echo wp_kses_post($policy->getPolicy()); ?></div>

            <button type="button" class="reach-btn reach-btn--primary" id="reach-privacy-accept">
                <span class="reach-btn__label">I accept</span>
                <span class="reach-btn__spinner" aria-hidden="true"></span>
            </button>
            <div id="reach-privacy-status" class="reach-status" role="status" aria-live="polite"></div>

            <script>
                window.REACH_PRIVACY = {
                    acceptUrl: <?php echo wp_json_encode(esc_url_raw(rest_url('reach/v1/privacy-acceptance'))); ?>,
                    token: <?php echo wp_json_encode($token, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
                    policy: <?php echo wp_json_encode(PrivacyInvitations::fingerprint($policy)); ?>
                };
            </script>
            <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/privacy.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
        <?php endif; ?>
    </main>

    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/textsize.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
</body>
</html>
