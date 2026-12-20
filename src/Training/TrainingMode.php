<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use Reach\Resolution\NearestMembersResolver;

/**
 * What Reach serves somebody who is signing in to train.
 *
 * A telephone responder whose certification is In Training may sign in
 * ({@see \Reach\Auth\OutreachEligibility::trains()}) but must not see real
 * members' numbers, record against them, or go on the real rota. They get
 * this instead: the made-up {@see TrainingDirectory}, the nearest-members
 * search run over it, and the {@see TrainingRota}.
 *
 * Training is not a flag the endpoints check on top of a normal session.
 * {@see \Reach\Session\CurrentSession::get()} still refuses a trainee, so
 * every endpoint that serves real data goes on refusing them without being
 * told about training at all; only the endpoints that take this object
 * serve them, and from here.
 */
final class TrainingMode
{
    public function __construct(
        public readonly TrainingDirectory $directory,
        public readonly NearestMembersResolver $resolver,
        public readonly TrainingRota $rota,
    ) {
    }
}
