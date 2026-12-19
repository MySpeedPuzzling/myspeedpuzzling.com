<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The lock of a lounge (venue-parts.md §4 "Who may be heard"): one per event day (its hall's scope). Every write of its
 * voices, raised hands, switches and chat numbers is serialized by it (LockUntilCommittedMiddleware, held until the
 * commit) - so 20 people asking at once open at most 12 microphones, and the chat's cursor follows the commits.
 */
final readonly class LoungeLock
{
    public static function key(string $scope): string
    {
        return 'online-lounge:' . strtolower($scope);
    }
}
