<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Responders\PrivacyInvitations;

/**
 * Asks somebody who has signed in to accept the privacy policy, or the current
 * version of it if they accepted another.
 *
 * PageRouter shows this in place of whichever page they asked for, until they
 * have. See privacy.php for the page an emailed link leads to.
 *
 * @var \Reach\Session\Session|null $session
 * @var string $sessionToken
 * @var \Unity\PrivacyPolicies\Interfaces\PrivacyPolicy $policy
 * @var bool $isNewVersion Whether they have accepted another version.
 */

$email      = $session !== null ? $session->email : '';
$acceptUrl  = esc_url_raw(rest_url('reach/v1/privacy-acceptance/signed-in'));
$signOutUrl = esc_url_raw(rest_url('reach/v1/oauth/signout'));
$signInUrl  = esc_url_raw(home_url('/reach/signin'));
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>">
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Privacy policy &mdash; Reach</title>
    <link rel="stylesheet" href="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/css/reach.css'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>">
    <script>try{var s=localStorage.getItem('reach.textSize');if(s==='large'||s==='xlarge')document.documentElement.setAttribute('data-reach-text',s);}catch(e){}</script>
</head>
<body class="reach-page reach-privacy">
    <main class="reach-card">
        <header class="reach-header">
            <h1 class="reach-title">Privacy policy</h1>
        </header>

        <p class="reach-subtitle"><?php echo $isNewVersion ? 'Our privacy policy has changed since you accepted it. ' : ''; ?>Before you carry on, please read our privacy policy (version <?php echo esc_html($policy->getVersion()); ?>), then press the button at the end. We will email you a copy.</p>

        <div class="reach-policy"><?php echo wp_kses_post($policy->getPolicy()); ?></div>

        <button type="button" class="reach-btn reach-btn--primary" id="reach-privacy-accept">
            <span class="reach-btn__label">I accept</span>
            <span class="reach-btn__spinner" aria-hidden="true"></span>
        </button>
        <div id="reach-privacy-status" class="reach-status" role="status" aria-live="polite"></div>

        <?php require REACH_PLUGIN_DIR . 'templates/partials/footer.php'; ?>
    </main>

    <script>
        window.REACH_CONFIG = {
            signOutUrl: <?php echo wp_json_encode($signOutUrl); ?>,
            signInUrl: <?php echo wp_json_encode($signInUrl); ?>,
            sessionToken: <?php echo wp_json_encode($sessionToken); ?>
        };
        window.REACH_PRIVACY = {
            acceptUrl: <?php echo wp_json_encode($acceptUrl); ?>,
            policy: <?php echo wp_json_encode(PrivacyInvitations::fingerprint($policy)); ?>,
            sessionToken: <?php echo wp_json_encode($sessionToken); ?>
        };
    </script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/signout.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/privacy.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
    <script src="<?php echo esc_url(REACH_PLUGIN_URL . 'assets/js/textsize.js'); ?>?v=<?php echo esc_attr(REACH_VERSION); ?>"></script>
</body>
</html>
