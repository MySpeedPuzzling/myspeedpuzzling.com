<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlan;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlannedCard;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The All chip's last 24 hours, most recent first (Jan 2026-12-09, after the first day of "Balanced": "the most recent
 * first … appreciated the grouping for same people or same puzzle" - docs/features/home-feed/ranking.md). PHP only, no
 * SQL, no clock: the same rows always give the same cards, so every page of one reading plans the same and a cursor
 * over the cards never repeats or skips one.
 *
 * Every finish is shown; only two groupings, each placed at the moment of its newest row:
 * 1. one player's session - 3 or more finishes with gaps under 45 minutes - is one busy card (public players only);
 * 2. of what is left, one puzzle finished by 3 or more people (a pair counts 2) with gaps under 45 minutes is one
 *    puzzle group.
 * Everything else is a card of its own. Facts (records, personal bests, "You: 41:12", a new puzzler) only decorate a
 * card; nothing is lifted, picked or hidden.
 */
final class FeedPlanner
{
    public const int SESSION_GAP_SECONDS = 45 * 60;
    public const int BUSY_MIN_FINISHES = 3;
    public const int GROUP_MIN_PEOPLE = 3;

    /**
     * @param list<FeedCandidate> $rows the window, in any order
     */
    public function plan(array $rows, FeedPlanContext $context): FeedPlan
    {
        usort($rows, static fn (FeedCandidate $a, FeedCandidate $b): int => [$b->occurredAt, $b->id] <=> [$a->occurredAt, $a->id]);

        $cards = [];
        /** @var array<string, true> $used */
        $used = [];

        // 1. One player's sessions of 3+
        $byActor = [];

        foreach ($rows as $row) {
            if ($row->isFinish() && $row->actorId !== null && $row->actorMasked === false) {
                $byActor[$row->actorId][] = $row;
            }
        }

        foreach ($byActor as $actorRows) {
            foreach (self::chains($actorRows) as $session) {
                if (count($session) < self::BUSY_MIN_FINISHES) {
                    continue;
                }

                $cards[] = $this->group(FeedCard::BUSY, $session, self::reason($session[0], $context), actorId: $session[0]->actorId);

                foreach ($session as $row) {
                    $used[$row->id] = true;
                }
            }
        }

        // 2. One puzzle, 3+ people, close together
        $byPuzzle = [];

        foreach ($rows as $row) {
            if ($row->isFinish() && $row->puzzleId !== null && isset($used[$row->id]) === false) {
                $byPuzzle[$row->puzzleId][] = $row;
            }
        }

        foreach ($byPuzzle as $puzzleId => $puzzleRows) {
            foreach (self::chains($puzzleRows) as $chain) {
                if (self::peopleIn($chain) < self::GROUP_MIN_PEOPLE) {
                    continue;
                }

                $cards[] = $this->group(FeedCard::PUZZLE_GROUP, $chain, '', puzzleId: (string) $puzzleId);

                foreach ($chain as $row) {
                    $used[$row->id] = true;
                }
            }
        }

        // 3. Every other row its own card
        foreach ($rows as $row) {
            if (isset($used[$row->id])) {
                continue;
            }

            $cards[] = new FeedPlannedCard(
                type: match ($row->kind) {
                    FeedEventKind::Listing => FeedCard::LISTING,
                    FeedEventKind::RoundResults => FeedCard::ROUND_RESULTS,
                    default => FeedCard::FINISH,
                },
                rowIds: [$row->id],
                at: $row->occurredAt,
                oldestAt: $row->occurredAt,
                reason: $row->isFinish() ? self::reason($row, $context) : FeedCard::REASON_CHIP,
                actorId: $row->actorMasked ? null : $row->actorId,
                puzzleId: $row->isFinish() ? $row->puzzleId : null,
            );
        }

        return new FeedPlan(FeedPlan::sorted($cards));
    }

    /**
     * Why a finish is in the list - the ⋯ menu and the context line depend on it; it never moves the card
     */
    private static function reason(FeedCandidate $row, FeedPlanContext $context): string
    {
        return match (true) {
            $context->isOwn($row) => FeedCard::REASON_OWN,
            $context->isFollowed($row) => FeedCard::REASON_FOLLOWED,
            $row->facts->firstResult && $row->actorMasked === false => FeedCard::REASON_NEW_PUZZLER,
            FeedAssembler::weightFor($row->facts, $row->weight, $row->hasPhoto, $context->preferences) >= FeedWeight::RARE => FeedCard::REASON_RARE,
            default => FeedCard::REASON_CHIP,
        };
    }

    /**
     * @param non-empty-list<FeedCandidate> $rows newest first
     */
    private function group(string $type, array $rows, string $reason, null|string $actorId = null, null|string $puzzleId = null): FeedPlannedCard
    {
        return new FeedPlannedCard(
            type: $type,
            rowIds: array_map(static fn (FeedCandidate $row): string => $row->id, $rows),
            at: $rows[0]->occurredAt,
            oldestAt: $rows[count($rows) - 1]->occurredAt,
            reason: $reason,
            actorId: $actorId,
            puzzleId: $puzzleId,
        );
    }

    /**
     * Rows (newest first) cut where a gap of 45 minutes or more lies between two of them
     *
     * @param non-empty-list<FeedCandidate> $rows
     * @return list<non-empty-list<FeedCandidate>>
     */
    private static function chains(array $rows): array
    {
        $chains = [];
        $current = [$rows[0]];

        for ($i = 1, $count = count($rows); $i < $count; $i++) {
            if (self::gap($current[count($current) - 1]->occurredAt, $rows[$i]->occurredAt) < self::SESSION_GAP_SECONDS) {
                $current[] = $rows[$i];

                continue;
            }

            $chains[] = $current;
            $current = [$rows[$i]];
        }

        $chains[] = $current;

        return $chains;
    }

    private static function gap(DateTimeImmutable $newer, DateTimeImmutable $older): int
    {
        return $newer->getTimestamp() - $older->getTimestamp();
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
}
