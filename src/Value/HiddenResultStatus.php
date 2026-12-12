<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A hidden result waits for its moment, or its release was refused and the owner was told (HiddenResultFailure says
 * why) - it is shown only after the owner fixed it, changed its time or deleted it.
 */
enum HiddenResultStatus: string
{
    case Waiting = 'waiting';
    case NeedsAttention = 'needs_attention';
}
