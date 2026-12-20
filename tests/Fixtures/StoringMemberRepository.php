<?php

declare(strict_types=1);

namespace Reach\Tests\Fixtures;

use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Testing\Doubles\InMemoryMemberRepository;

/**
 * Unity's in-memory repository, plus the two things adding a responder needs:
 * save() gives a new member an ID and keeps them, as the real one does, and
 * writes can be made to fail or to be quietly ignored.
 */
final class StoringMemberRepository implements MemberRepository
{
    private InMemoryMemberRepository $inner;

    public bool $writesFail = false;
    public bool $writesAreIgnored = false;

    /** @param array<int, Member> $members */
    public function __construct(array $members = [])
    {
        $this->inner = new InMemoryMemberRepository($members);
    }

    public function save(Member $member): bool
    {
        if ($this->writesFail) {
            return false;
        }
        if ($this->writesAreIgnored) {
            return true;
        }

        if ($member->getId() === 0) {
            // The only way to set a stub's ID is to build another one.
            $id = 1 + max([0, ...array_map(static fn (Member $m): int => $m->getId(), $this->inner->findAll())]);
            $member = (new FakeMemberFactory())->createNew(
                id: $id,
                anonymousName: $member->getAnonymousName(),
                homeGroup: $member->getHomeGroup(),
                personalEmail: $member->getPersonalEmail(),
                mobileNumber: $member->getMobileNumber(),
                landlineNumber: $member->getLandlineNumber(),
                preferredContact: $member->getPreferredContact(),
                twelfthStepper: $member->isTwelfthStepper(),
                telephoneResponder: $member->isTelephoneResponder(),
                responderCertification: $member->getResponderCertification(),
                telephonePanellist: $member->isTelephonePanellist(),
                assignedPanellist: $member->getAssignedPanellist(),
                gdprAccepted: $member->isGdprAccepted(),
                verified: $member->isVerified(),
            );
            $this->inner = new InMemoryMemberRepository([...$this->inner->findAll(), $member]);

            return true;
        }

        return $this->inner->save($member);
    }

    public function update(Member $member): bool
    {
        return $this->save($member);
    }

    public function findById(int $id): ?Member
    {
        return $this->inner->findById($id);
    }

    public function findByEmail(string $email): ?Member
    {
        return $this->inner->findByEmail($email);
    }

    public function findByValue(string $key, string $value): ?Member
    {
        return $this->inner->findByValue($key, $value);
    }

    public function findAll(array $args = []): array
    {
        return $this->inner->findAll($args);
    }

    public function findTelephoneResponders(): array
    {
        return $this->inner->findTelephoneResponders();
    }

    public function count(array $args = []): int
    {
        return $this->inner->count($args);
    }

    public function create(string $anonymousName): int
    {
        return $this->inner->create($anonymousName);
    }

    public function delete(int $id): bool
    {
        return $this->inner->delete($id);
    }
}
