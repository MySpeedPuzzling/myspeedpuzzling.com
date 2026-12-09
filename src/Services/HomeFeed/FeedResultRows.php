<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\FeedEvent;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\SolvingTimeSource;

/**
 * Which results become a `finish` row of Home's feed and what the row holds (docs/features/home-feed/phase-2-feed.md
 * "Write path") - shared by the live writer, the edit refresh and the backfill.
 */
readonly final class FeedResultRows
{
    // A result typed in long after it was solved is history, not news (D3)
    public const int LATE_LOGGED_DAYS = 7;

    public function __construct(
        private FeedFactsCalculator $factsCalculator,
        private ClockInterface $clock,
    ) {
    }

    public static function dedupeKey(string $solvingTimeId): string
    {
        return 'finish:' . strtolower($solvingTimeId);
    }

    /**
     * No row for imports (an event's or a spreadsheet's), bulk "Mark as solved" backlogs (logged at the moment of marking,
     * never told to followers), tracker-less results, unfinished results, relay legs and
     * results solved more than a week before they were logged. Relax solves and times needing verification get one -
     * the latter is filtered when the feed is read, so a later decision shows or hides it at once.
     */
    public function belongsInFeed(PuzzleSolvingTime $solvingTime): bool
    {
        if (
            $solvingTime->player === null
            || $solvingTime->createdVia === SolvingTimeSource::EventImport
            || $solvingTime->createdVia === SolvingTimeSource::SpreadsheetImport
            || $solvingTime->createdVia === SolvingTimeSource::Bulk
            || $solvingTime->isUnfinished()
            || $solvingTime->isRelayResult()
        ) {
            return false;
        }

        $finishedAt = $solvingTime->finishedAt;

        return $finishedAt === null
            || $finishedAt >= $solvingTime->trackedAt->modify('-' . self::LATE_LOGGED_DAYS . ' days');
    }

    public function create(PuzzleSolvingTime $solvingTime): FeedEvent
    {
        $actor = $solvingTime->tracker();
        $calculated = $this->factsCalculator->calculate($solvingTime->id->toString(), $actor->id->toString());

        return new FeedEvent(
            id: Uuid::uuid7(),
            kind: FeedEventKind::Finish,
            dedupeKey: self::dedupeKey($solvingTime->id->toString()),
            occurredAt: $solvingTime->trackedAt,
            actor: $actor,
            participantIds: $solvingTime->memberPlayerIds(),
            actorCountry: self::country($actor->country),
            competitionId: $solvingTime->competition?->id,
            solvingTime: $solvingTime,
            listing: null,
            competitionRound: null,
            piecesCount: $solvingTime->puzzle->piecesCount,
            weight: $calculated['weight'],
            facts: $calculated['facts']->toArray(),
            createdAt: $this->clock->now(),
        );
    }

    public function refresh(FeedEvent $feedEvent, PuzzleSolvingTime $solvingTime): void
    {
        $actor = $solvingTime->tracker();
        // As of the result's original tracked_at, like the backfill: an edit never swaps "3rd of 214" for today's rank
        $calculated = $this->factsCalculator->calculate($solvingTime->id->toString(), $actor->id->toString());

        $feedEvent->refresh(
            facts: $calculated['facts'],
            weight: $calculated['weight'],
            piecesCount: $solvingTime->puzzle->piecesCount,
            participantIds: $solvingTime->memberPlayerIds(),
            actorCountry: self::country($actor->country),
            competitionId: $solvingTime->competition?->id,
            now: $this->clock->now(),
        );
    }

    private static function country(null|string $country): null|string
    {
        return $country !== null && strlen($country) === 2 ? strtolower($country) : null;
    }
}
