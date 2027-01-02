<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Controller\Admin\SuspiciousTimes\TimeVerificationController;
use Symfony\Component\Validator\Constraints\Length;

final class MarkResultTimeFormData
{
    #[Length(max: TimeVerificationController::NOTE_MAX_LENGTH)]
    public null|string $note = null;
    /** The entry the moderator looks at (SuspicionFingerprint) */
    public null|string $fingerprint = null;
}
