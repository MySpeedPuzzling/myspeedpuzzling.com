<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who types the venue's passcode (VenueDoorPolicy). Recognised = VenueDoorProof other than None.
 */
enum VenueDoorPasscode: string
{
    // Everybody, also who we recognise (hosts never: they do not stand at the door)
    case Everyone = 'everyone';
    // Only who we do not recognise
    case Strangers = 'strangers';
    // Nobody - the venue only has to be open
    case Nobody = 'nobody';
}
