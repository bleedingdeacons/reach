<?php

declare(strict_types=1);

namespace Reach\Responders;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Groups\Interfaces\GroupRepository;

/**
 * The home groups offered when applying or recommending somebody.
 *
 * The page lists these and the endpoint accepts only these, so the two cannot
 * disagree: an unpublished group is neither offered nor taken.
 */
final class GroupChoices
{
    public function __construct(private readonly GroupRepository $groups)
    {
    }

    /** @return array<int, string> Group name by ID, in name order. */
    public function all(): array
    {
        $choices = [];

        foreach ($this->groups->findAll() as $group) {
            $title = trim($group->getTitle());
            if ($title !== '') {
                $choices[$group->getId()] = $title;
            }
        }

        uasort($choices, strnatcasecmp(...));

        return $choices;
    }
}
