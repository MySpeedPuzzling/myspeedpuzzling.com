<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorProof;

/**
 * One open event's door as the visitor of the venue page meets it (OnlineVenueController): the event's policy and what
 * the door makes of this visitor (VenueDoor::assess())
 */
final readonly class VenueDoorOfEvent
{
    public function __construct(
        public VenueDoorPolicy $policy,
        public VenueDoorAssessment $assessment,
    ) {
    }

    public function asksPasscode(): bool
    {
        return $this->assessment->asksPasscode;
    }

    public function isHost(): bool
    {
        return $this->assessment->proof === VenueDoorProof::Host;
    }

    public function proof(): string
    {
        return $this->assessment->proof->value;
    }

    /**
     * The name of the remembered device's or account's earlier place - what greets them
     */
    public function rememberedName(): null|string
    {
        return $this->assessment->remembered?->name;
    }

    public function takesGuests(): bool
    {
        return $this->policy->takesGuests();
    }
}
