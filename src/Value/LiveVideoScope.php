<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * Which live video room something is about (docs/features/online-competitions/venue.md §2.2, LiveVideoRoom::$scope):
 * - `hall:{competitionId}:{Y-m-d}` - one per event day: everybody of the rounds starting that day (in the round's zone);
 * - `studio:{roundId}` - the round's studio, where the public watch page looks.
 * A token's `room: "hall" | "studio"` (LiveVideoRoomKind) picks one for the round it is asked for.
 *
 * The hall of a day is also its lounge (docs/features/online-competitions/venue-parts.md §4): the lounge's voices, hands,
 * chat and switches are keyed by the hall's value. A table of the lounge (F3) is `table:{id}` - a meeting of its own, its
 * chat keyed by it too (LoungeTables, venue-parts.md §4 "As built: F3").
 */
final readonly class LiveVideoScope
{
    public const string HALL = 'hall';
    public const string STUDIO = 'studio';
    public const string TABLE = 'table';

    private function __construct(
        public string $value,
        public string $kind,
    ) {
    }

    public static function of(LiveVideoRoomKind $room, CompetitionRound $round): self
    {
        return match ($room) {
            LiveVideoRoomKind::Hall => self::hall($round),
            LiveVideoRoomKind::Studio => self::studio($round->id->toString()),
        };
    }

    public static function hall(CompetitionRound $round): self
    {
        return new self(self::HALL . ':' . strtolower($round->competition->id->toString()) . ':' . self::day($round), self::HALL);
    }

    /**
     * The event day a round belongs to (`Y-m-d`, in the round's zone) - the hall's, and the one a person's number is for
     * (LiveVideoMember::$day)
     */
    public static function day(CompetitionRound $round): string
    {
        return $round->startsAt->setTimezone(new \DateTimeZone($round->displayTimezone()))->format('Y-m-d');
    }

    /**
     * A stored value (LiveVideoVoice::$scope, OnlineLounge::$scope) - its kind is its prefix
     */
    public static function fromValue(string $value): self
    {
        $value = strtolower($value);

        return new self($value, match (true) {
            str_starts_with($value, self::STUDIO . ':') => self::STUDIO,
            str_starts_with($value, self::TABLE . ':') => self::TABLE,
            default => self::HALL,
        });
    }

    /**
     * A table of a lounge (F3): its own meeting of at most 8 people, everybody there heard by everybody
     */
    public static function table(string $tableId): self
    {
        return new self(self::TABLE . ':' . strtolower($tableId), self::TABLE);
    }

    /**
     * The table a scope is of - null for a hall or a studio
     */
    public function tableId(): null|string
    {
        return $this->kind === self::TABLE ? substr($this->value, strlen(self::TABLE) + 1) : null;
    }

    /**
     * The round a studio is of - null for a hall
     */
    public function studioRoundId(): null|string
    {
        return $this->kind === self::STUDIO ? substr($this->value, strlen(self::STUDIO) + 1) : null;
    }

    public static function studio(string $roundId): self
    {
        return new self(self::STUDIO . ':' . strtolower($roundId), self::STUDIO);
    }
}
