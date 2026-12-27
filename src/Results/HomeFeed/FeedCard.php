<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\FeedMoment;
use SpeedPuzzling\Web\Value\FeedRowIds;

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
    // A puzzle question routed to the viewer (docs/features/home-feed/phase-5-puzzle-qa.md) - $question
    public const string QUESTION = 'question';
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
    // A new puzzler's first result (FeedPlanner, at most one per 2-hour block)
    public const string REASON_NEW_PUZZLER = 'new_puzzler';

    // A group's expanded rows from this many on load when it is opened (hub_feed_group): three "N more" bodies were 200 KB
    // of a 372 KB first page on production (docs/features/home-feed/ranking.md "Group rows load on open")
    public const int LAZY_MIN_ROWS = 4;
    // ...and up to this many: the rows' ids ride the frame's URL (23 characters a row), kept under the 8 KB a proxy may
    // allow; a bigger group (a whole event's puzzle) renders its rows inline as before
    public const int LAZY_MAX_ROWS = 300;

    // One puzzle again and again: up to this many times all stand on the card
    public const int TIMES_SHOWN = 5;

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
        public null|QuestionForYou $question = null,
        // A finish shown as a big moment (FeedAssembler::momentOf()), null = an ordinary one
        public null|FeedMoment $moment = null,
    ) {
    }

    /**
     * The expanded rows come later, in a frame that loads on open (a group of 4-300 finishes)
     */
    public function opensLater(): bool
    {
        $rows = count($this->rows);

        return $this->isOnePuzzleAgain() === false && in_array($this->type, [self::MORE, self::BUSY, self::PUZZLE_GROUP], true) && $rows >= self::LAZY_MIN_ROWS && $rows <= self::LAZY_MAX_ROWS;
    }

    /**
     * The rows' feed_event ids for the frame's URL (FeedRowIds), in the card's order
     */
    public function rowKeys(): string
    {
        return FeedRowIds::encode(array_map(static fn (FeedRow $row): string => $row->id, $this->rows));
    }

    /**
     * How many lines the expanded list has - the placeholder holds about their height until the frame comes
     */
    public function bodyLines(): int
    {
        return match ($this->type) {
            self::MORE => count($this->byPlayer()),
            self::BUSY => count($this->puzzles()),
            default => count($this->rows),
        };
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
        return self::peopleIn($this->rows);
    }

    /**
     * People in rows: a pair/team counts its members (D21), a solo player once however often they finished - one
     * player's four finishes of one puzzle are never "4 puzzlers"
     *
     * @param list<FeedRow> $rows
     */
    public static function peopleIn(array $rows): int
    {
        $solo = [];
        $people = 0;

        foreach ($rows as $index => $row) {
            if ($row->members === []) {
                $solo[$row->actorId ?? 'row:' . $index] = true;
            } else {
                $people += $row->peopleCount();
            }
        }

        return $people + count($solo);
    }

    /**
     * Rows of the same puzzle together (the latest puzzle first): "Puzzle Moment: Italy ×4" is one thumbnail and one row
     * with its four times, the best first. Only for rows of one player (a busy card, a player's block)
     *
     * @param list<FeedRow> $rows
     * @return list<array{row: FeedRow, rows: list<FeedRow>}>
     */
    public static function byPuzzle(array $rows): array
    {
        $groups = [];

        foreach ($rows as $index => $row) {
            $key = $row->puzzleId ?? 'row:' . $index;
            $groups[$key] ??= ['row' => $row, 'rows' => []];
            $groups[$key]['rows'][] = $row;
        }

        foreach ($groups as $key => $group) {
            // The best time first, a relax finish (no time) last
            usort($group['rows'], static fn (FeedRow $a, FeedRow $b): int => [$a->seconds === null, $a->seconds] <=> [$b->seconds === null, $b->seconds]);
            $groups[$key] = $group;
        }

        return array_values($groups);
    }

    /**
     * @return list<array{row: FeedRow, rows: list<FeedRow>}>
     */
    public function puzzles(): array
    {
        return self::byPuzzle($this->rows);
    }

    /**
     * A session of one puzzle only ("Tree Decorating ×3"): shown as one finish with all its times
     * (`cards/_same_puzzle.html.twig`), there is nothing to open
     */
    public function isOnePuzzleAgain(): bool
    {
        return $this->type === self::BUSY && count($this->puzzles()) === 1;
    }

    /**
     * The one result the card is about - what it opens, and whose applause and comments it carries: a finish, or the best
     * time of one puzzle finished again and again. Null for every other card
     */
    public function result(): null|FeedRow
    {
        return match (true) {
            $this->type === self::FINISH => $this->row,
            $this->isOnePuzzleAgain() => $this->puzzles()[0]['rows'][0],
            default => null,
        };
    }

    /**
     * The times that stand on the card of one puzzle finished again and again, the fastest first. When they are too many
     * "+N" takes the last one's line, so it never says "+1" in the room of the time it hides
     *
     * @return list<FeedRow>
     */
    public function timesShown(): array
    {
        $rows = $this->puzzles()[0]['rows'] ?? [];

        return count($rows) > self::TIMES_SHOWN ? array_slice($rows, 0, self::TIMES_SHOWN - 1) : $rows;
    }

    /**
     * Whom one puzzle finished again and again names: the pair or team when the same people did every one of them, else
     * the player whose session it is (once alone, once in a pair)
     *
     * @return list<FeedMember>
     */
    public function sessionPeople(): array
    {
        $first = $this->rows[0] ?? null;

        if ($first === null) {
            return [];
        }

        $people = static function (FeedRow $row): array {
            $ids = $row->participantIds;
            sort($ids);

            return [count($row->members), $ids];
        };

        foreach ($this->rows as $row) {
            if ($people($row) !== $people($first)) {
                return $first->actor !== null ? [$first->actor] : [];
            }
        }

        return $first->members !== [] ? $first->members : ($first->actor !== null ? [$first->actor] : []);
    }

    /**
     * A puzzle group's rows as a ranking when it opens (Jan 2026-12-10): the fastest first, a relax finish (no time)
     * last, equal times by the earlier finish
     *
     * @return list<FeedRow>
     */
    public function rowsFastestFirst(): array
    {
        $rows = $this->rows;
        usort($rows, static fn (FeedRow $a, FeedRow $b): int => [$a->seconds === null, $a->seconds, $a->occurredAt] <=> [$b->seconds === null, $b->seconds, $b->occurredAt]);

        return $rows;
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
     * How many different people finished in a group card ("12 puzzlers"): the registered participants of its rows, once
     * each - a count only, so a private person is counted, never named
     */
    public function puzzlerCount(): int
    {
        $ids = [];

        foreach ($this->rows as $row) {
            foreach ($row->participantIds as $id) {
                $ids[$id] = true;
            }
        }

        return max(1, count($ids));
    }

    /**
     * A group card's rows per player, in the order of each player's latest finish (the rows come newest first): the
     * solo finishes of one public player share a block, a pair/team or a masked (private) finish stays a block of its
     * own - masked rows carry no id to group by, and must not be told apart by grouping either
     *
     * @return list<array{member: null|FeedMember, rows: list<FeedRow>, puzzles: list<array{row: FeedRow, rows: list<FeedRow>}>}>
     */
    public function byPlayer(): array
    {
        $blocks = [];

        foreach ($this->rows as $index => $row) {
            $member = $row->actor;
            $groupable = $row->members === [] && $member !== null && $member->isPrivate === false && $member->playerId !== null;
            $key = $groupable ? 'player:' . $member->playerId : 'row:' . $index;

            if (isset($blocks[$key])) {
                $blocks[$key]['rows'][] = $row;

                continue;
            }

            $blocks[$key] = ['member' => $member, 'rows' => [$row]];
        }

        return array_values(array_map(
            static fn (array $block): array => [...$block, 'puzzles' => self::byPuzzle($block['rows'])],
            $blocks,
        ));
    }

    /**
     * The "+N" after a group card's avatars: what the expanded list holds beyond the people pictured - a puzzle group's
     * results (one row each, a pair's or team's result once), the "N more" card's players (one block each). Never its
     * people: one team result of 4 is one row (Jan 2026-12-09, "it says 4 puzzlers and +3 but clicking shows only…")
     */
    public function stackRest(): int
    {
        $items = $this->type === self::MORE ? count($this->byPlayer()) : count($this->rows);

        return max(0, $items - count($this->stack()));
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
