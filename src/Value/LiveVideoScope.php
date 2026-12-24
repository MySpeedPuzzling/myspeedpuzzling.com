<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * Which live video room something is about (docs/features/online-competitions/venue.md §2.2, LiveVideoRoom::$scope):
 * - `hall:{competitionId}:{Y-m-d}` - one per event day: everybody of the rounds starting that day (in the round's zone);
 * - `studio:{roundId}` - the round's studio, where the public watch page looks (no new keys from 2026-12-24 on);
 * - `stage:{competitionId}:{Y-m-d}` - the public stage meeting of an event day (venue-parts.md §3 "As built: A0"): the
 *   hosts on the Stage and the guests standing publish into it too, spectators watch it with a hidden key. Made on first
 *   need, only while "Allow spectators" is on - never asked for by a page's `room` (LiveVideoRoomKind::askable()).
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
    public const string STAGE = 'stage';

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
            LiveVideoRoomKind::Stage => self::stage($round),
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
            str_starts_with($value, self::STAGE . ':') => self::STAGE,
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

    /**
     * The public stage meeting of the round's event day - keyed on the event and the day like the hall, never on a round
     */
    public static function stage(CompetitionRound $round): self
    {
        return new self(self::STAGE . ':' . strtolower($round->competition->id->toString()) . ':' . self::day($round), self::STAGE);
    }

    public static function studio(string $roundId): self
    {
        return new self(self::STUDIO . ':' . strtolower($roundId), self::STUDIO);
    }

    /**
     * hall() of a round known only by its start and its zone (EditionRoundDetail: the resolved display zone) - the same
     * `hall:{competitionId}:{Y-m-d}`, for a page that links a day (the event page's "Watch the broadcast")
     */
    public static function hallOn(string $competitionId, \DateTimeImmutable $startsAt, string $timezone): string
    {
        return self::HALL . ':' . strtolower($competitionId) . ':' . $startsAt->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
    }
}
