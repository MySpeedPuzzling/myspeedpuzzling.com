<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a push does to a card on the lock screen: Apple's words, Android's data message has the same
 */
enum LiveCardEvent: string
{
    case Start = 'start';
    case Update = 'update';
    case End = 'end';
}
