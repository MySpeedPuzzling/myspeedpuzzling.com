<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * One `feed_event` row with everything its card shows, as GetHomeFeedRows read it for this viewer (privacy applied)
 */
readonly final class FeedRow
{
    /**
     * @param list<string> $participantIds registered people of the row (actor + pair/team) - never rendered
     * @param list<FeedMember> $members pair/team members (the actor first), masked for the viewer
     * @param list<string> $photos stored paths of the photos shown to this viewer, cover first
     */
    public function __construct(
        public string $id,
        public FeedEventKind $kind,
        public DateTimeImmutable $occurredAt,
        public int $weight,
        public FeedFacts $facts,
        public null|string $actorId,
        public null|FeedMember $actor,
        public array $participantIds,
        public null|int $piecesCount,
        public null|string $puzzleId = null,
        public null|string $puzzleName = null,
        public null|string $puzzleImage = null,
        public null|string $puzzleImageRatio = null,
        public null|string $brandName = null,
        public null|string $timeId = null,
        public null|int $seconds = null,
        public null|string $puzzlingType = null,
        public null|string $comment = null,
        public null|DateTimeImmutable $finishedAt = null,
        public array $members = [],
        public array $photos = [],
        public null|string $competitionName = null,
        public null|string $competitionSlug = null,
        public null|string $listingId = null,
        public null|string $listingType = null,
        public null|float $price = null,
        public null|string $currency = null,
        public null|string $condition = null,
        public bool $onWishlist = false,
        public null|string $roundName = null,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $roundGeneratedName = null,
        public null|string $roundSlug = null,
        // The event's series: an edition's (links go to edition_detail - an edition slug is unique only within its
        // series), or a series pick without an edition (competitionName null, the series alone)
        public null|string $seriesSlug = null,
        public null|string $seriesName = null,
        // A whole box is offered: `puzzleName` is its name, `puzzleImage` its picture, and there is no puzzleId
        public null|OfferedBox $box = null,
    ) {
    }

    /**
     * Where the event tag and the round card link - null when a slug is missing (path() never gets a null)
     *
     * @return null|array{route: string, parameters: array<string, string>}
     */
    public function eventLink(): null|array
    {
        if ($this->competitionSlug === null) {
            return $this->competitionName === null && $this->seriesSlug !== null
                ? ['route' => 'competition_series_detail', 'parameters' => ['slug' => $this->seriesSlug]]
                : null;
        }

        return $this->seriesSlug !== null
            ? ['route' => 'edition_detail', 'parameters' => ['seriesSlug' => $this->seriesSlug, 'editionSlug' => $this->competitionSlug]]
            : ['route' => 'event_detail', 'parameters' => ['slug' => $this->competitionSlug]];
    }

    /**
     * @return null|array{route: string, parameters: array<string, string>}
     */
    public function roundResultsLink(): null|array
    {
        if ($this->competitionSlug === null || $this->roundSlug === null) {
            return null;
        }

        return $this->seriesSlug !== null
            ? ['route' => 'edition_round_results', 'parameters' => ['seriesSlug' => $this->seriesSlug, 'editionSlug' => $this->competitionSlug, 'roundSlug' => $this->roundSlug]]
            : ['route' => 'event_round_results', 'parameters' => ['slug' => $this->competitionSlug, 'roundSlug' => $this->roundSlug]];
    }

    public function eventLabel(): null|string
    {
        return $this->competitionName ?? $this->seriesName;
    }

    public function isGroup(): bool
    {
        return $this->puzzlingType !== null && $this->puzzlingType !== 'solo';
    }

    /**
     * People in group counts: a pair counts 2 (D21)
     */
    public function peopleCount(): int
    {
        return max(1, count($this->members));
    }

    public function hasPhoto(): bool
    {
        return $this->photos !== [];
    }

    public function isRelax(): bool
    {
        return $this->kind === FeedEventKind::Finish && $this->seconds === null;
    }

    /**
     * "Finished Tuesday": the solve day differs from the logged day (D3)
     */
    public function finishedOnAnotherDay(): bool
    {
        return $this->finishedAt !== null && $this->finishedAt->format('Y-m-d') !== $this->occurredAt->format('Y-m-d');
    }

    public function involves(string $playerId): bool
    {
        return in_array(strtolower($playerId), $this->participantIds, true);
    }

    /**
     * @param list<string> $playerIds
     */
    public function involvesAny(array $playerIds): bool
    {
        return array_intersect($this->participantIds, $playerIds) !== [];
    }
}
