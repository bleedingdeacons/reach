<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The foot of every signed-in page: who is signed in, and the sign-out button.
 * A responder in training also sees "Training" beneath the button, so the mode
 * they are in stays in view after the notice at the top has scrolled away.
 *
 * @var string    $email      The signed-in member's email address.
 * @var bool|null $isTraining Whether the page is being shown to a trainee.
 */
?>
<footer class="reach-footer">
    <div class="reach-footer__who"><?php echo esc_html($email); ?></div>
    <div class="reach-footer__account">
        <button type="button" class="reach-signout" id="reach-signout">Sign out</button>
        <?php if ($isTraining ?? false) : ?>
            <span class="reach-footer__mode">Training</span>
        <?php endif; ?>
    </div>
</footer>
