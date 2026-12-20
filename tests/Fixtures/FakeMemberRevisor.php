<?php

declare(strict_types=1);

namespace Reach\Tests\Fixtures;

use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\MemberStub;

/**
 * MemberRevisor fake: the base member with the named fields changed.
 *
 * The result shares the base member's extended values, because the real ones
 * belong to the post rather than to either object.
 */
final class FakeMemberRevisor implements MemberRevisor
{
    public function revise(
        Member $base,
        ?string $anonymousName = null,
        ?bool $showAnonymousName = null,
        ?bool $showMemberProfile = null,
        ?string $anonymousProfile = null,
        ?int $intergroupPosition = null,
        ?string $intergroupPositionRotation = null,
        ?int $homeGroup = null,
        ?bool $isGSR = null,
        ?string $personalEmail = null,
        ?string $mobileNumber = null,
        ?string $landlineNumber = null,
        ?PreferredContact $preferredContact = null,
        ?bool $twelfthStepper = null,
        ?bool $telephoneResponder = null,
        ?ResponderCertification $responderCertification = null,
        ?bool $telephonePanellist = null,
        ?int $assignedPanellist = null,
        ?string $area = null,
        ?array $accepts = null,
        ?bool $gdprAccepted = null,
        ?string $gdprAcceptedAt = null,
        ?string $gdprAcceptanceVersion = null,
        ?string $gdprAcceptanceMethod = null,
        ?string $gdprAcceptanceStatement = null,
        ?bool $verified = null,
        ?bool $hasTransport = null,
        ?array $availability = null
    ): Member {
        $changes = array_filter(get_defined_vars(), static fn (mixed $value): bool => $value !== null);
        unset($changes['base']);

        $revised = new class (...($changes + [
            'id'                         => $base->getId(),
            'anonymousName'              => $base->getAnonymousName(),
            'showAnonymousName'          => $base->showAnonymousName(),
            'showMemberProfile'          => $base->showMemberProfile(),
            'anonymousProfile'           => $base->getAnonymousProfile(),
            'intergroupPosition'         => $base->getIntergroupPosition(),
            'intergroupPositionRotation' => $base->getIntergroupPositionRotation(),
            'homeGroup'                  => $base->getHomeGroup(),
            'isGSR'                      => $base->isGSR(),
            'personalEmail'              => $base->getPersonalEmail(),
            'mobileNumber'               => $base->getMobileNumber(),
            'landlineNumber'             => $base->getLandlineNumber(),
            'preferredContact'           => $base->getPreferredContact(),
            'twelfthStepper'             => $base->isTwelfthStepper(),
            'telephoneResponder'         => $base->isTelephoneResponder(),
            'responderCertification'     => $base->getResponderCertification(),
            'telephonePanellist'         => $base->isTelephonePanellist(),
            'assignedPanellist'          => $base->getAssignedPanellist(),
            'area'                       => $base->getArea(),
            'accepts'                    => $base->getAccepts(),
            'gdprAccepted'               => $base->isGdprAccepted(),
            'gdprAcceptedAt'             => $base->getGdprAcceptedAt(),
            'gdprAcceptanceVersion'      => $base->getGdprAcceptanceVersion(),
            'gdprAcceptanceMethod'       => $base->getGdprAcceptanceMethod(),
            'gdprAcceptanceStatement'    => $base->getGdprAcceptanceStatement(),
            'verified'                   => $base->isVerified(),
            'hasTransport'               => $base->hasTransport(),
            'availability'               => $base->getAvailability(),
        ])) extends MemberStub {
            public ?Member $values = null;

            public function getUnityExtendedValue(string $key): ?string
            {
                return $this->values?->getUnityExtendedValue($key);
            }

            public function setUnityExtendedValue(string $key, string $value): void
            {
                $this->values?->setUnityExtendedValue($key, $value);
            }

            public function deleteUnityExtendedValue(string $key): void
            {
                $this->values?->deleteUnityExtendedValue($key);
            }
        };
        $revised->values = $base;

        return $revised;
    }
}
