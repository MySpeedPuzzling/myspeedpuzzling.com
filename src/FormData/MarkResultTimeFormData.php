<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

final class MarkResultTimeFormData
{
    public null|string $note = null;
    /** The entry the moderator looks at (SuspicionFingerprint) */
    public null|string $fingerprint = null;
}
