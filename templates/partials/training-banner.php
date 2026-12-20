<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Says, at the top of every page a trainee is shown, that what is on it is
 * made up. Included only when $isTraining; see PageRouter.
 *
 * @var string|null $trainingHint A line for this page, or null.
 */
?>
<div class="reach-notice reach-notice--training" role="note">
    <p class="reach-notice__title">Training</p>
    <p class="reach-notice__body">Everyone and every shift here is made up, so practise freely: nothing you do is real or seen by anyone else.<?php if (!empty($trainingHint)): ?> <?php echo esc_html($trainingHint); ?><?php endif; ?></p>
</div>
