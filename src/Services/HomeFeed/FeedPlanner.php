<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlan;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlannedCard;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The All chip's "Balanced" ranking (Jan, 2026-12-09; docs/features/home-feed/ranking.md). PHP only, no SQL, no clock:
 * the same rows and context always give the same plan, so a reload or the next page never reshuffles anything.
 *
 * Every row belongs to one absolute 2-hour UTC block and one part (new since the seen mark, or seen before); every
 * multi-row card is cut at both edges. Within the window, newest hour first:
 * 1. the viewer's own and followed players' finishes - always a card; a session of 3+ (gaps under 45 min) is one busy
 *    card; lift 2 h;
 * 2. rare moments (a puzzle record of 10+, a milestone, a first 1000+) - always a card; one player's rare rows in one
 *    block are one streak (the busy card); lift 1 h;
 * 3. a new puzzler's first result (public profiles only, the window holds no others) - at most one per block, taking
 *    one of its hour's slots below; lift 20 min;
 * 4. the hour's best of everyone by FeedScore, 1-3 slots by the hour's volume, with the penalties (another card of the
 *    player in the window −30, at most 2 a day; the puzzle already carded in the block −15; their session already
 *    shown −40), each needing S ≥ 25; lift 20 min;
 * 5. per block and part the leftovers: one busy player (3+) or else one puzzle group (3+ people), and one "N more".
 * Wishlist listings and round results are cards of their own (no lift). Pages and order: FeedPlan.
 */
final class FeedPlanner
{
    public const int BLOCK_SECONDS = 7200;
    public const int LIFT_PERSONAL = 120;
    public const int LIFT_RARE = 60;
    public const int LIFT_BEST = 20;
    public const int SESSION_GAP_SECONDS = 45 * 60;
    public const int BUSY_MIN_FINISHES = 3;
    public const int GROUP_MIN_PEOPLE = 3;
    public const int BEST_PER_PLAYER = 2;
    public const int PLAYER_PENALTY = 30;
    public const int PUZZLE_PENALTY = 15;
    public const int SESSION_PENALTY = 40;

    public function __construct(
        private readonly FeedScore $score,
    ) {
    }

    /**
     * Best-of-everyone cards in a UTC hour, by the hour's volume (every row of the window in that hour)
     */
    public static function slots(int $rowsInHour): int
    {
        return match (true) {
            $rowsInHour < 40 => 1,
            $rowsInHour < 90 => 2,
            default => 3,
        };
    }

    public static function blockStartOf(DateTimeImmutable $at): int
    {
        $timestamp = $at->getTimestamp();

        return $timestamp - ($timestamp % self::BLOCK_SECONDS);
    }

    /**
     * @param list<FeedCandidate> $rows the window, in any order
     */
    public function plan(array $rows, FeedPlanContext $context): FeedPlan
    {
        usort($rows, static fn (FeedCandidate $a, FeedCandidate $b): int => [$b->occurredAt, $b->id] <=> [$a->occurredAt, $a->id]);

        /** @var array<int, list<FeedPlannedCard>> $blocks */
        $blocks = [];
        /** @var array<string, true> $used */
        $used = [];
        /** @var array<string, int> $playerCards cards of a player anywhere in the window so far */
        $playerCards = [];
        /** @var array<int, array<string, true>> $blockPuzzles */
        $blockPuzzles = [];

        $add = function (FeedPlannedCard $card) use (&$blocks, &$used, &$playerCards, &$blockPuzzles): void {
            $block = $card->blockStart->getTimestamp();
            $blocks[$block][] = $card;

            foreach ($card->rowIds as $id) {
                $used[$id] = true;
            }

            if ($card->actorId !== null && $card->type !== FeedCard::BUSY) {
                $playerCards[$card->actorId] = ($playerCards[$card->actorId] ?? 0) + 1;
            }

            if ($card->puzzleId !== null) {
                $blockPuzzles[$block][$card->puzzleId] = true;
            }
        };

        $personal = [];
        $rare = [];
        $rest = [];

        foreach ($rows as $row) {
            if ($row->isFinish() === false) {
                $add($this->single($row, $row->kind === FeedEventKind::Listing ? FeedCard::LISTING : FeedCard::ROUND_RESULTS, FeedCard::REASON_CHIP, 0, $context));

                continue;
            }

            if ($context->isOwn($row) || $context->isFollowed($row)) {
                $personal[] = $row;
            } elseif (FeedScore::effectiveWeight($row->facts, $row->weight, $row->hasPhoto, $context->preferences) >= FeedWeight::RARE) {
                $rare[] = $row;
            } else {
                $rest[] = $row;
            }
        }

        // 1. Own and followed: always a card, a session of 3+ in one block and part is one busy card
        $sessions = [];

        foreach ($personal as $row) {
            $own = $context->isOwn($row);
            $who = $own ? 'own' : ($row->actorId ?? $row->id);
            $sessions[$who . '|' . $this->unitKey($row, $context)][] = $row;
        }

        foreach ($sessions as $unitRows) {
            foreach ($this->splitSessions($unitRows) as $session) {
                $first = $session[0];
                $reason = $context->isOwn($first) ? FeedCard::REASON_OWN : FeedCard::REASON_FOLLOWED;

                if (count($session) >= self::BUSY_MIN_FINISHES && $first->actorMasked === false && $first->actorId !== null && self::sameActor($session)) {
                    $add($this->group(FeedCard::BUSY, $session, $reason, self::LIFT_PERSONAL, $context, actorId: $first->actorId));

                    continue;
                }

                foreach ($session as $row) {
                    $add($this->single($row, FeedCard::FINISH, $reason, self::LIFT_PERSONAL, $context));
                }
            }
        }

        // 2. Rare moments: one card each, one player's in one block and part one streak
        $streaks = [];

        foreach ($rare as $row) {
            $who = $row->actorMasked || $row->actorId === null ? 'row:' . $row->id : $row->actorId;
            $streaks[$who . '|' . $this->unitKey($row, $context)][] = $row;
        }

        foreach ($streaks as $streak) {
            if (count($streak) > 1) {
                $add($this->group(FeedCard::BUSY, $streak, FeedCard::REASON_RARE, self::LIFT_RARE, $context, actorId: $streak[0]->actorId));
                $playerCards[(string) $streak[0]->actorId] = ($playerCards[(string) $streak[0]->actorId] ?? 0) + 1;

                continue;
            }

            $add($this->single($streak[0], FeedCard::FINISH, FeedCard::REASON_RARE, self::LIFT_RARE, $context));
        }

        // 3. One new puzzler's first result per block - the best of them
        $newcomers = [];
        // A new puzzler's card takes one of its hour's best-of-everyone slots: welcomed, never on top of the budget
        $slotsTaken = [];

        foreach ($rest as $row) {
            if ($row->facts->firstResult && $row->actorMasked === false) {
                $newcomers[self::blockStartOf($row->occurredAt)][] = $row;
            }
        }

        foreach ($newcomers as $candidates) {
            usort($candidates, fn (FeedCandidate $a, FeedCandidate $b): int => [$this->score->newPuzzler($b, $context), $b->occurredAt, $b->id] <=> [$this->score->newPuzzler($a, $context), $a->occurredAt, $a->id]);
            $add($this->single($candidates[0], FeedCard::FINISH, FeedCard::REASON_NEW_PUZZLER, self::LIFT_BEST, $context));
            $hour = intdiv($candidates[0]->occurredAt->getTimestamp(), 3600);
            $slotsTaken[$hour] = ($slotsTaken[$hour] ?? 0) + 1;
        }

        // 4. The best of everyone, hour by hour
        $hourVolume = [];
        $byHour = [];

        foreach ($rows as $row) {
            $hour = intdiv($row->occurredAt->getTimestamp(), 3600);
            $hourVolume[$hour] = ($hourVolume[$hour] ?? 0) + 1;
        }

        $pool = array_values(array_filter($rest, static fn (FeedCandidate $row): bool => isset($used[$row->id]) === false && $row->actorMasked === false));
        $sessionOf = $this->sessionsOf($pool);
        $base = [];

        foreach ($pool as $row) {
            $byHour[intdiv($row->occurredAt->getTimestamp(), 3600)][] = $row;
            $base[$row->id] = $this->score->score($row, $context);
        }

        $bestOf = [];
        $shownSessions = [];

        foreach ($byHour as $hour => $hourRows) {
            $picked = $slotsTaken[$hour] ?? 0;
            $slots = self::slots($hourVolume[$hour] ?? 0);

            while ($picked < $slots) {
                $best = null;
                $bestScore = PHP_INT_MIN;

                foreach ($hourRows as $row) {
                    $actor = $row->actorId ?? 'row:' . $row->id;

                    if (isset($used[$row->id]) || ($bestOf[$actor] ?? 0) >= self::BEST_PER_PLAYER) {
                        continue;
                    }

                    $session = $sessionOf[$row->id];
                    $points = $base[$row->id]
                        - self::PLAYER_PENALTY * ($playerCards[$actor] ?? 0)
                        - (isset($blockPuzzles[self::blockStartOf($row->occurredAt)][(string) $row->puzzleId]) ? self::PUZZLE_PENALTY : 0)
                        - ($session['size'] >= self::BUSY_MIN_FINISHES && isset($shownSessions[$session['key']]) ? self::SESSION_PENALTY : 0);

                    if ($best === null || $points > $bestScore || ($points === $bestScore && [$row->occurredAt, $row->id] > [$best->occurredAt, $best->id])) {
                        $best = $row;
                        $bestScore = $points;
                    }
                }

                if ($best === null || $bestScore < FeedScore::THRESHOLD) {
                    break;
                }

                $add($this->single($best, FeedCard::FINISH, FeedCard::REASON_BEST, self::LIFT_BEST, $context));
                $actor = $best->actorId ?? 'row:' . $best->id;
                $bestOf[$actor] = ($bestOf[$actor] ?? 0) + 1;
                $shownSessions[$sessionOf[$best->id]['key']] = true;
                $picked++;
            }
        }

        // 5. The leftovers of each block and part: one busy player or one puzzle group, then one "N more"
        $leftovers = [];

        foreach ($rows as $row) {
            if ($row->isFinish() && isset($used[$row->id]) === false) {
                $leftovers[$this->unitKey($row, $context)][] = $row;
            }
        }

        foreach ($leftovers as $unitRows) {
            $group = $this->busyPlayer($unitRows) ?? $this->puzzleGroup($unitRows);

            if ($group !== null) {
                $add($this->group($group['type'], $group['rows'], '', 0, $context, actorId: $group['actorId'], puzzleId: $group['puzzleId']));
                $grouped = array_flip(array_map(static fn (FeedCandidate $row): string => $row->id, $group['rows']));
                $unitRows = array_values(array_filter($unitRows, static fn (FeedCandidate $row): bool => isset($grouped[$row->id]) === false));
            }

            if ($unitRows !== []) {
                $add($this->group(FeedCard::MORE, $unitRows, '', 0, $context));
            }
        }

        krsort($blocks);

        return new FeedPlan($blocks);
    }

    /**
     * The block and part of a row: no multi-row card crosses either
     */
    private function unitKey(FeedCandidate $row, FeedPlanContext $context): string
    {
        return self::blockStartOf($row->occurredAt) . '|' . ($this->isNew($row, $context) ? 'new' : 'seen');
    }

    private function isNew(FeedCandidate $row, FeedPlanContext $context): bool
    {
        return $context->seenUntil === null || $row->occurredAt > $context->seenUntil;
    }

    private function single(FeedCandidate $row, string $type, string $reason, int $lift, FeedPlanContext $context): FeedPlannedCard
    {
        return new FeedPlannedCard(
            type: $type,
            rowIds: [$row->id],
            at: $row->occurredAt,
            reason: $reason,
            lift: $lift,
            blockStart: self::utc(self::blockStartOf($row->occurredAt)),
            isNew: $this->isNew($row, $context),
            actorId: $row->actorMasked ? null : $row->actorId,
            puzzleId: $row->isFinish() ? $row->puzzleId : null,
        );
    }

    /**
     * @param non-empty-list<FeedCandidate> $rows newest first, one block and part
     */
    private function group(string $type, array $rows, string $reason, int $lift, FeedPlanContext $context, null|string $actorId = null, null|string $puzzleId = null): FeedPlannedCard
    {
        return new FeedPlannedCard(
            type: $type,
            rowIds: array_map(static fn (FeedCandidate $row): string => $row->id, $rows),
            at: $rows[0]->occurredAt,
            reason: $reason,
            lift: $lift,
            blockStart: self::utc(self::blockStartOf($rows[0]->occurredAt)),
            isNew: $this->isNew($rows[0], $context),
            actorId: $actorId,
            puzzleId: $puzzleId,
        );
    }

    /**
     * One player's rows (newest first) cut where a gap of 45 minutes or more lies between two finishes
     *
     * @param non-empty-list<FeedCandidate> $rows
     * @return list<non-empty-list<FeedCandidate>>
     */
    private function splitSessions(array $rows): array
    {
        $sessions = [];
        $current = [$rows[0]];

        for ($i = 1, $count = count($rows); $i < $count; $i++) {
            if ($current[count($current) - 1]->occurredAt->getTimestamp() - $rows[$i]->occurredAt->getTimestamp() < self::SESSION_GAP_SECONDS) {
                $current[] = $rows[$i];

                continue;
            }

            $sessions[] = $current;
            $current = [$rows[$i]];
        }

        $sessions[] = $current;

        return $sessions;
    }

    /**
     * Every pool row's session over the whole window (a player's finishes with gaps under 45 minutes) - for the penalty
     * on a second card of a session already shown
     *
     * @param list<FeedCandidate> $rows newest first
     * @return array<string, array{key: string, size: int}>
     */
    private function sessionsOf(array $rows): array
    {
        $byActor = [];

        foreach ($rows as $row) {
            $byActor[$row->actorId ?? 'row:' . $row->id][] = $row;
        }

        $sessions = [];

        foreach ($byActor as $actorRows) {
            foreach ($this->splitSessions($actorRows) as $session) {
                $key = $session[0]->id;

                foreach ($session as $row) {
                    $sessions[$row->id] = ['key' => $key, 'size' => count($session)];
                }
            }
        }

        return $sessions;
    }

    /**
     * @param list<FeedCandidate> $rows
     */
    private static function sameActor(array $rows): bool
    {
        return count(array_unique(array_map(static fn (FeedCandidate $row): string => (string) $row->actorId, $rows))) === 1;
    }

    /**
     * The player with the most leftovers, 3 or more (public only - a masked row is never grouped by player)
     *
     * @param list<FeedCandidate> $rows newest first
     * @return null|array{type: string, rows: non-empty-list<FeedCandidate>, actorId: null|string, puzzleId: null|string}
     */
    private function busyPlayer(array $rows): null|array
    {
        $byActor = [];

        foreach ($rows as $row) {
            if ($row->actorId !== null && $row->actorMasked === false) {
                $byActor[$row->actorId][] = $row;
            }
        }

        $best = null;

        foreach ($byActor as $actorId => $actorRows) {
            if (count($actorRows) >= self::BUSY_MIN_FINISHES && ($best === null || count($actorRows) > count($best['rows']))) {
                $best = ['type' => FeedCard::BUSY, 'rows' => $actorRows, 'actorId' => (string) $actorId, 'puzzleId' => null];
            }
        }

        return $best;
    }

    /**
     * The puzzle with the most people among the leftovers, 3 or more (a pair counts 2, one player once)
     *
     * @param list<FeedCandidate> $rows newest first
     * @return null|array{type: string, rows: non-empty-list<FeedCandidate>, actorId: null|string, puzzleId: null|string}
     */
    private function puzzleGroup(array $rows): null|array
    {
        $byPuzzle = [];

        foreach ($rows as $row) {
            if ($row->puzzleId !== null) {
                $byPuzzle[$row->puzzleId][] = $row;
            }
        }

        $best = null;
        $bestPeople = 0;

        foreach ($byPuzzle as $puzzleId => $puzzleRows) {
            $people = self::peopleIn($puzzleRows);

            if ($people >= self::GROUP_MIN_PEOPLE && $people > $bestPeople) {
                $best = ['type' => FeedCard::PUZZLE_GROUP, 'rows' => $puzzleRows, 'actorId' => null, 'puzzleId' => (string) $puzzleId];
                $bestPeople = $people;
            }
        }

        return $best;
    }

    /**
     * People in rows, as FeedCard::peopleIn(): a pair/team counts its members, a solo player once
     *
     * @param list<FeedCandidate> $rows
     */
    private static function peopleIn(array $rows): int
    {
        $solo = [];
        $people = 0;

        foreach ($rows as $row) {
            if ($row->isTeam()) {
                $people += $row->people;
            } else {
                $solo[$row->actorMasked || $row->actorId === null ? 'row:' . $row->id : $row->actorId] = true;
            }
        }

        return $people + count($solo);
    }

    private static function utc(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
    }
}
