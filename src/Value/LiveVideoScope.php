<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * Which live video room something is about (docs/features/online-competitions/venue.md §2.2, LiveVideoRoom::$scope):
 * - `hall:{competitionId}:{Y-m-d}` - one per event day: everybody of the rounds starting that day (in the round's zone);
 * - `studio:{roundId}` - the round's studio, where the public watch page looks.
 * A token's `room: "hall" | "studio"` (LiveKitRoomKind) picks one for the round it is asked for.
 */
final readonly class LiveVideoScope
{
    public const string HALL = 'hall';
    public const string STUDIO = 'studio';

    private function __construct(
        public string $value,
        public string $kind,
    ) {
    }

    public static function of(LiveKitRoomKind $room, CompetitionRound $round): self
    {
        return match ($room) {
            LiveKitRoomKind::Hall => self::hall($round),
            LiveKitRoomKind::Studio => self::studio($round->id->toString()),
        };
    }

    public static function hall(CompetitionRound $round): self
    {
        $day = $round->startsAt->setTimezone(new \DateTimeZone($round->displayTimezone()))->format('Y-m-d');

        return new self(self::HALL . ':' . strtolower($round->competition->id->toString()) . ':' . $day, self::HALL);
    }

    public static function studio(string $roundId): self
    {
        return new self(self::STUDIO . ':' . strtolower($roundId), self::STUDIO);
    }
}
