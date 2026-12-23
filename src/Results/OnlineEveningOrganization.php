<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * An organisation whose team the player is on and that has an online venue - "An online evening" is offered for it
 * (GetOnlineEveningOrganizations, creation-wizard.md "An online evening")
 */
readonly final class OnlineEveningOrganization
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $countryCode,
        // An approved organisation's team publishes at once (OrganizationApprovalPolicy), else an admin checks first
        public bool $isApproved,
    ) {
    }
}
