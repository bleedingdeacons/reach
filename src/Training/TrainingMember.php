<?php

declare(strict_types=1);

namespace Reach\Training;

if (!defined('ABSPATH')) {
    exit;
}

use Unity\Members\Availability;
use Unity\Members\Interfaces\Member;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;

/**
 * A made-up member, for the training directory.
 *
 * Nobody here exists. The phone numbers are from the ranges Ofcom keeps for
 * drama (07700 900xxx, 0117 496 0xxx), so ringing one reaches nobody, and the
 * ids are far above any WordPress post id (see {@see TrainingDirectory::FIRST_ID}),
 * so none can be taken for a real member's.
 *
 * Read-only: setting an extended value is ignored. Nothing a trainee does can
 * change one of these, which is the point.
 */
final class TrainingMember implements Member
{
    /**
     * @param list<string> $accepts
     * @param non-empty-list<Availability> $availability
     */
    public function __construct(
        private readonly int $id,
        private readonly string $anonymousName,
        private readonly bool $twelfthStepper = false,
        private readonly bool $telephoneResponder = false,
        private readonly ResponderCertification $certification = ResponderCertification::None,
        private readonly string $area = '',
        private readonly array $accepts = [],
        private readonly string $mobileNumber = '',
        private readonly string $landlineNumber = '',
        private readonly PreferredContact $preferredContact = PreferredContact::Mobile,
        private readonly bool $hasTransport = false,
        private readonly array $availability = [Availability::All],
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getAnonymousName(): string
    {
        return $this->anonymousName;
    }

    public function showAnonymousName(): bool
    {
        return true;
    }

    public function showMemberProfile(): bool
    {
        return false;
    }

    public function getAnonymousProfile(): string
    {
        return '';
    }

    public function getIntergroupPosition(): int
    {
        return 0;
    }

    public function getIntergroupPositionRotation(): string
    {
        return '';
    }

    public function getHomeGroup(): int
    {
        return 0;
    }

    public function isGSR(): bool
    {
        return false;
    }

    public function getMeetingPO(): mixed
    {
        return null;
    }

    public function getPersonalEmail(): string
    {
        return '';
    }

    public function getMobileNumber(): string
    {
        return $this->mobileNumber;
    }

    public function getLandlineNumber(): string
    {
        return $this->landlineNumber;
    }

    public function getPreferredContact(): PreferredContact
    {
        // Unity's rule: with one number there is nothing to choose between.
        if ($this->landlineNumber === '') {
            return PreferredContact::Mobile;
        }

        return $this->mobileNumber === '' ? PreferredContact::Landline : $this->preferredContact;
    }

    public function isTwelfthStepper(): bool
    {
        return $this->twelfthStepper;
    }

    public function isTelephoneResponder(): bool
    {
        return $this->telephoneResponder;
    }

    public function getResponderCertification(): ResponderCertification
    {
        return $this->telephoneResponder ? $this->certification : ResponderCertification::None;
    }

    public function isTelephonePanellist(): bool
    {
        return false;
    }

    public function getAssignedPanellist(): int
    {
        return 0;
    }

    public function getArea(): string
    {
        return $this->area;
    }

    /** @return list<string> */
    public function getAccepts(): array
    {
        return $this->accepts;
    }

    public function isGdprAccepted(): bool
    {
        return true;
    }

    public function getGdprAcceptedAt(): string
    {
        return '';
    }

    public function getGdprAcceptanceVersion(): string
    {
        return '';
    }

    public function getGdprAcceptanceMethod(): string
    {
        return '';
    }

    public function getGdprAcceptanceStatement(): string
    {
        return '';
    }

    public function isVerified(): bool
    {
        return true;
    }

    public function hasTransport(): bool
    {
        return $this->hasTransport;
    }

    /** @return non-empty-list<Availability> */
    public function getAvailability(): array
    {
        return $this->availability;
    }

    public function getUpdated(): string
    {
        return '';
    }

    public function getUnityExtendedValue(string $key): ?string
    {
        return null;
    }

    public function setUnityExtendedValue(string $key, string $value): void
    {
    }

    public function deleteUnityExtendedValue(string $key): void
    {
    }

    /** @return array<string, string> */
    public function allUnityExtendedValues(): array
    {
        return [];
    }
}
