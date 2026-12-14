<?php

declare(strict_types=1);

namespace Reach\Tests\Fixtures;

use LogicException;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicyRepository;

/** A site with one active privacy policy, or none. */
final class FakePrivacyPolicyRepository implements PrivacyPolicyRepository
{
    public function __construct(public ?PrivacyPolicy $active = null)
    {
    }

    public static function policy(string $text, string $version = '3', int $id = 50): PrivacyPolicy
    {
        return new class ($text, $version, $id) implements PrivacyPolicy {
            public function __construct(
                private string $text,
                private string $version,
                private int $id,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getTitle(): string
            {
                return 'Privacy policy';
            }

            public function getPolicy(): string
            {
                return $this->text;
            }

            public function getVersion(): string
            {
                return $this->version;
            }

            public function isActive(): bool
            {
                return true;
            }

            public function getUpdated(): string
            {
                return '';
            }
        };
    }

    public function findActive(): ?PrivacyPolicy
    {
        return $this->active;
    }

    public function findById(int $id): ?PrivacyPolicy
    {
        return $this->active?->getId() === $id ? $this->active : null;
    }

    public function findAll(array $args = []): array
    {
        return $this->active !== null ? [$this->active] : [];
    }

    public function count(array $args = []): int
    {
        return count($this->findAll());
    }

    public function create(string $title): int
    {
        throw new LogicException('Not needed by these tests');
    }

    public function save(PrivacyPolicy $policy): bool
    {
        throw new LogicException('Not needed by these tests');
    }

    public function update(PrivacyPolicy $policy): bool
    {
        throw new LogicException('Not needed by these tests');
    }

    public function delete(int $id): bool
    {
        throw new LogicException('Not needed by these tests');
    }
}
