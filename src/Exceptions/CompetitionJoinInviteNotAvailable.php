<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A co-puzzler pick that can no longer be accepted (docs/features/online-competitions/join-link.md D5): answered
 * already, the member row or its event gone, or a block between the two players either way. The page says one neutral
 * line - it never tells a block apart.
 */
final class CompetitionJoinInviteNotAvailable extends \Exception
{
}
