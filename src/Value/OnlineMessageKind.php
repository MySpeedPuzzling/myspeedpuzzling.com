<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a puzzler's message to the hosts says (venue-parts.md §2 "Message the hosts"): "I'm done - my time is …" (the
 * claimed moment is the time), "I have a problem", or a typed text. A host's message is always `text`.
 */
enum OnlineMessageKind: string
{
    case Done = 'done';
    case Problem = 'problem';
    case Text = 'text';
}
