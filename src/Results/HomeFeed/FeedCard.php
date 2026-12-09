<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;

/**
 * One card or marker of Home's feed, as FeedAssembler placed it. `type` picks the template
 * (`templates/home_feed/cards/<type>.html.twig`); `domId` is stable across renders (the morph and Back keep it) and is
 * never a player id - a feed_event id, or a group key built from the hour and the puzzle.
 */
readonly final class FeedCard
{
    public const string FINISH = 'finish';
    public const string PUZZLE_GROUP = 'puzzle_group';
    public const string MORE = 'more';
    public const string BUSY = 'busy';
    public const string LISTING = 'listing';
    public const string ROUND_RESULTS = 'round_results';
    public const string BEAT = 'beat';
    public const string BEAT_MORE = 'beat_more';
    public const string CAUGHT_UP = 'caught_up';
    public const string EARLIER_DAY = 'earlier_day';
    public const string END = 'end';
    public const string GUEST_FOLLOWING = 'guest_following';
    public const string NO_FOLLOWS = 'no_follows';

    // Why a finish got its own card - the ⋯ menu and "Show fewer like this" depend on it
    public const string REASON_OWN = 'own';
    public const string REASON_FOLLOWED = 'followed';
    public const string REASON_RARE = 'rare';
    public const string REASON_BEST = 'best';
    public const string REASON_CHIP = 'chip';

    /**
     * @param list<FeedRow> $rows a group card's finishes
     * @param array<string, int|string|bool|null> $extra
     */
    public function __construct(
        public string $type,
        public string $domId,
        public DateTimeImmutable $at,
        public null|FeedRow $row = null,
        public array $rows = [],
        public string $reason = '',
        public array $extra = [],
        public null|BeatYourTime $beat = null,
    ) {
    }

    public function isMarker(): bool
    {
        return in_array($this->type, [self::CAUGHT_UP, self::EARLIER_DAY, self::END, self::GUEST_FOLLOWING, self::NO_FOLLOWS], true);
    }

    /**
     * People in a group card: a pair counts 2 (D21)
     */
    public function peopleCount(): int
    {
        return array_sum(array_map(static fn (FeedRow $row): int => $row->peopleCount(), $this->rows));
    }

    /**
     * The fastest timed finish of a group - relax solves are never "fastest"
     */
    public function fastest(): null|FeedRow
    {
        $timed = array_filter($this->rows, static fn (FeedRow $row): bool => $row->seconds !== null);

        if ($timed === []) {
            return null;
        }

        usort($timed, static fn (FeedRow $a, FeedRow $b): int => $a->seconds <=> $b->seconds);

        return $timed[0];
    }

    /**
     * Up to 5 public people of a group card for the avatar stack (private people are counted, never pictured)
     *
     * @return list<FeedMember>
     */
    public function stack(): array
    {
        $members = [];

        foreach ($this->rows as $row) {
            if ($row->actor !== null && $row->actor->isPrivate === false) {
                $members[$row->actor->playerId ?? ''] = $row->actor;
            }
        }

        return array_slice(array_values($members), 0, 5);
    }
}
