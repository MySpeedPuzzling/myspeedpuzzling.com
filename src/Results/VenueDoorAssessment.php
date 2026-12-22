<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Value\VenueDoorProof;

/**
 * What the online venue's door makes of somebody (VenueDoor::assess()): what recognises them, whether they type the
 * passcode, and the place of the check-in a remembered device or account names (its name greets them)
 */
final readonly class VenueDoorAssessment
{
    public function __construct(
        public VenueDoorProof $proof,
        public bool $asksPasscode,
        public null|CompetitionParticipant $remembered = null,
    ) {
    }

    public function isRecognised(): bool
    {
        return $this->proof !== VenueDoorProof::None;
    }
}
