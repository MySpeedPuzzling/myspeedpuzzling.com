<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * An online message that is not taken (venue-parts.md §2): `empty`, `too_long` (over OnlineMessage::MAX_TEXT_LENGTH
 * characters - never cut), `too_many_now` (the minute's limit - the page keeps it and sends it again later),
 * `too_many_in_round` (the round's limit - given up), `not_in_round` (the round is not one of the event's online rounds),
 * `taken` (the id belongs to somebody else's message).
 */
final class OnlineMessageRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Online message refused: ' . $reason);
    }
}
