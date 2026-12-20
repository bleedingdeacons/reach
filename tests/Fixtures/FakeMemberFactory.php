<?php

declare(strict_types=1);

namespace Reach\Tests\Fixtures;

use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\MemberStub;

/** MemberFactory fake: what it is given, it puts on a member. */
final class FakeMemberFactory implements MemberFactory
{
    public function createFromSource(int $id): Member
    {
        return new MemberStub(id: $id);
    }

    public function createNew(
        int $id,
        string $anonymousName = '',
        bool $showAnonymousName = false,
        bool $showMemberProfile = false,
        string $anonymousProfile = '',
        int $intergroupPosition = 0,
        string $intergroupPositionRotation = '',
        int $homeGroup = 0,
        bool $isGSR = false,
        mixed $meetingPO = null,
        string $personalEmail = '',
        string $mobileNumber = '',
        string $landlineNumber = '',
        PreferredContact $preferredContact = PreferredContact::Mobile,
        bool $twelfthStepper = false,
        bool $telephoneResponder = false,
        ResponderCertification $responderCertification = ResponderCertification::None,
        bool $telephonePanellist = false,
        int $assignedPanellist = 0,
        string $area = '',
        array $accepts = [],
        bool $gdprAccepted = false,
        string $gdprAcceptedAt = '',
        string $gdprAcceptanceVersion = '',
        string $gdprAcceptanceMethod = '',
        string $gdprAcceptanceStatement = '',
        string $updated = '',
        bool $verified = true,
        bool $hasTransport = false,
        array $availability = []
    ): Member {
        // MemberStub's constructor takes the same parameters by name.
        return new MemberStub(...get_defined_vars());
    }
}
