<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * Turns a slice of feed rows into cards (docs/features/home-feed/phase-2-feed.md "Ordering and grouping"). PHP only,
 * no SQL. The All chip's last 24 hours are budgeted per hour so "You're all caught up" can be reached (D-volume):
 *
 * 1. the viewer's own and followed players' finishes, every one its own card;
 * 2. rare moments (weight 3: a puzzle record, a milestone, a first of a big piece count), subject only to their switch;
 * 3. at most 4 more cards: ≤ 2 best of everyone (weight 1-2, then a public photo, then newest), ≤ 1 busy player or
 *    puzzle group (≥ 3 people), and exactly one "N more finishes" with every other leftover - a singleton never gets a
 *    card of its own (D-singletons).
 *
 * Wishlist listings and round results are cards of their own. Earlier days are highlights: at most 12 cards a day.
 * Every other chip lists its rows one by one.
 */
final class FeedAssembler
{
    public const int CARDS_PER_PAGE = 25;
    public const int EARLIER_DAY_CARDS = 12;
    private const int BEST_PER_HOUR = 2;
    private const int GROUP_MIN_PEOPLE = 3;
    private const int BUSY_MIN_FINISHES = 3;

    /**
     * The All chip's first 24 hours: whole hours, newest first, until the page holds about 25 cards
     *
     * @param list<FeedRow> $rows newest first
     * @param list<string> $followedIds
     * @return array{cards: list<FeedCard>, lastRow: null|FeedRow}
     */
    public function recent(array $rows, null|string $viewerId, array $followedIds, FeedPreferences $preferences, bool $sliceWasFull): array
    {
        $hours = [];

        foreach ($rows as $row) {
            $hours[$row->occurredAt->format('Y-m-d H')][] = $row;
        }

        // A full slice may end in the middle of an hour: that hour goes to the next page (unless it is the only one)
        if ($sliceWasFull && count($hours) > 1) {
            array_pop($hours);
        }

        $cards = [];
        $lastRow = null;

        foreach ($hours as $hourKey => $hourRows) {
            if (count($cards) >= self::CARDS_PER_PAGE) {
                break;
            }

            $cards = [...$cards, ...$this->hour((string) $hourKey, $hourRows, $viewerId, $followedIds, $preferences)];
            $lastRow = $hourRows[array_key_last($hourRows)];
        }

        return ['cards' => $cards, 'lastRow' => $lastRow];
    }

    /**
     * @param list<FeedRow> $rows one hour, newest first
     * @param list<string> $followedIds
     * @return list<FeedCard>
     */
    public function hour(string $hourKey, array $rows, null|string $viewerId, array $followedIds, FeedPreferences $preferences): array
    {
        $personal = [];
        $rare = [];
        $others = [];
        $standalone = [];

        foreach ($rows as $row) {
            if ($row->kind !== FeedEventKind::Finish) {
                $standalone[] = $this->single($row, FeedCard::REASON_CHIP);

                continue;
            }

            if ($viewerId !== null && $row->involves($viewerId)) {
                $personal[] = $this->single($row, FeedCard::REASON_OWN);
            } elseif ($row->involvesAny($followedIds)) {
                $personal[] = $this->single($row, FeedCard::REASON_FOLLOWED);
            } elseif (self::effectiveWeight($row, $preferences) >= FeedWeight::RARE) {
                $rare[] = $this->single($row, FeedCard::REASON_RARE);
            } else {
                $others[] = $row;
            }
        }

        // The hour's best of everyone: weight first, then a photo, then newest
        $candidates = array_values(array_filter($others, static fn (FeedRow $row): bool => self::effectiveWeight($row, $preferences) >= FeedWeight::CARD));
        usort($candidates, static fn (FeedRow $a, FeedRow $b): int => [self::effectiveWeight($b, $preferences), $b->hasPhoto(), $b->occurredAt] <=> [self::effectiveWeight($a, $preferences), $a->hasPhoto(), $a->occurredAt]);
        $best = array_slice($candidates, 0, self::BEST_PER_HOUR);
        $bestIds = array_map(static fn (FeedRow $row): string => $row->id, $best);
        $leftovers = array_values(array_filter($others, static fn (FeedRow $row): bool => !in_array($row->id, $bestIds, true)));

        $capped = array_map(fn (FeedRow $row): FeedCard => $this->single($row, FeedCard::REASON_BEST), $best);

        // One group slot: a busy player wins over a puzzle group, the other goes into "more"
        $group = $this->busyPlayer($hourKey, $leftovers) ?? $this->puzzleGroup($hourKey, $leftovers);

        if ($group !== null) {
            $capped[] = $group;
            $groupIds = array_map(static fn (FeedRow $row): string => $row->id, $group->rows);
            $leftovers = array_values(array_filter($leftovers, static fn (FeedRow $row): bool => !in_array($row->id, $groupIds, true)));
        }

        if ($leftovers !== []) {
            $capped[] = new FeedCard(
                type: FeedCard::MORE,
                domId: 'feed-more-' . str_replace(' ', '-', $hourKey),
                at: $leftovers[0]->occurredAt,
                rows: $leftovers,
                extra: ['hour' => $hourKey],
            );
        }

        $cards = [...$personal, ...$standalone, ...$rare];
        usort($cards, static fn (FeedCard $a, FeedCard $b): int => $b->at <=> $a->at);
        usort($capped, static fn (FeedCard $a, FeedCard $b): int => self::cappedOrder($a) <=> self::cappedOrder($b));

        return [...$cards, ...$capped];
    }

    /**
     * An earlier day of the All chip: its highlights - rare, then big, then the best 3 photo finishes, then the viewer's
     * own and followed players' - at most 12, newest first under the day's header
     *
     * @param list<FeedRow> $rows the day, newest first
     * @param list<string> $followedIds
     * @return list<FeedCard>
     */
    public function earlierDay(DateTimeImmutable $day, array $rows, null|string $viewerId, array $followedIds, FeedPreferences $preferences): array
    {
        $picked = [];
        $add = function (FeedRow $row, string $reason) use (&$picked): void {
            if (!isset($picked[$row->id]) && count($picked) < self::EARLIER_DAY_CARDS) {
                $picked[$row->id] = $this->single($row, $reason);
            }
        };

        foreach ([FeedWeight::RARE, FeedWeight::BIG] as $weight) {
            foreach ($rows as $row) {
                if ($row->kind === FeedEventKind::Finish && self::effectiveWeight($row, $preferences) >= $weight) {
                    $add($row, $weight === FeedWeight::RARE ? FeedCard::REASON_RARE : FeedCard::REASON_BEST);
                }
            }
        }

        foreach ($rows as $row) {
            if ($row->kind !== FeedEventKind::Finish) {
                $add($row, FeedCard::REASON_CHIP);
            }
        }

        if ($preferences->isOn(FeedCardKind::Photos)) {
            $photos = array_values(array_filter($rows, static fn (FeedRow $row): bool => $row->hasPhoto()));
            usort($photos, static fn (FeedRow $a, FeedRow $b): int => [$b->weight, $b->occurredAt] <=> [$a->weight, $a->occurredAt]);

            foreach (array_slice($photos, 0, 3) as $row) {
                $add($row, FeedCard::REASON_BEST);
            }
        }

        foreach ($rows as $row) {
            if ($row->kind === FeedEventKind::Finish && $viewerId !== null && $row->involves($viewerId)) {
                $add($row, FeedCard::REASON_OWN);
            } elseif ($row->kind === FeedEventKind::Finish && $row->involvesAny($followedIds)) {
                $add($row, FeedCard::REASON_FOLLOWED);
            }
        }

        if ($picked === []) {
            return [];
        }

        $cards = array_values($picked);
        usort($cards, static fn (FeedCard $a, FeedCard $b): int => $b->at <=> $a->at);

        $records = count(array_filter($rows, static fn (FeedRow $row): bool => $row->facts->isRecordType()));
        $photoCount = count(array_filter($rows, static fn (FeedRow $row): bool => $row->hasPhoto()));

        return [
            new FeedCard(
                type: FeedCard::EARLIER_DAY,
                domId: 'feed-day-' . $day->format('Y-m-d'),
                at: $day,
                extra: ['records' => $records, 'photos' => $photoCount, 'finishes' => count($rows)],
            ),
            ...$cards,
        ];
    }

    /**
     * Every other chip: each row its own card, newest first
     *
     * @param list<FeedRow> $rows
     * @param list<string> $followedIds
     * @return list<FeedCard>
     */
    public function plain(array $rows, null|string $viewerId, array $followedIds, FeedChip $chip): array
    {
        return array_map(function (FeedRow $row) use ($viewerId, $followedIds, $chip): FeedCard {
            $reason = FeedCard::REASON_CHIP;

            if ($row->kind === FeedEventKind::Finish) {
                $reason = match (true) {
                    $viewerId !== null && $row->involves($viewerId) => FeedCard::REASON_OWN,
                    $row->involvesAny($followedIds) => FeedCard::REASON_FOLLOWED,
                    $chip === FeedChip::Records => FeedCard::REASON_RARE,
                    default => FeedCard::REASON_CHIP,
                };
            }

            return $this->single($row, $reason);
        }, $rows);
    }

    /**
     * The weight that counts for this viewer: a switched-off kind's facts make no card of their own, a shown photo
     * earns a card (decided at read time - photos can be made public or hidden later)
     */
    public static function effectiveWeight(FeedRow $row, FeedPreferences $preferences): int
    {
        $facts = $row->facts;
        $weight = $row->weight;

        if ($preferences->isOn(FeedCardKind::Milestones) === false && ($facts->isMilestone() || $facts->firstOfPieces !== null)) {
            $weight = $facts->puzzleRecord ? $weight : min($weight, FeedWeight::CARD);
        }

        if ($preferences->isOn(FeedCardKind::Records) === false && $facts->isRecordType()) {
            $weight = $facts->isMilestone() && $preferences->isOn(FeedCardKind::Milestones) ? $weight : FeedWeight::PLAIN;
        }

        if ($preferences->isOn(FeedCardKind::Photos) && $row->hasPhoto()) {
            $weight = max($weight, FeedWeight::CARD);
        }

        return $weight;
    }

    /**
     * The single caught-up marker (D-merge): where the viewer left off when that was within the last 24 hours, else
     * where the feed crosses 24 hours. Placed before the first card at or under the seen mark - on top of a next page
     * too, when the pages before were all newer. On the first page a mark above every card places nothing: nothing new,
     * the marker would only push the feed down. `settled`: the marker is placed or can no longer come (the mark has been
     * passed) - the next pages then never add one (HomeFeedReader).
     *
     * @param list<FeedCard> $cards
     * @return array{cards: list<FeedCard>, settled: bool}
     */
    public function placeSeenMarker(array $cards, DateTimeImmutable $seenUntil, bool $firstPage = true): array
    {
        foreach ($cards as $index => $card) {
            if ($card->isMarker() === false && $card->at <= $seenUntil) {
                if ($index === 0 && $firstPage) {
                    return ['cards' => $cards, 'settled' => true];
                }

                array_splice($cards, $index, 0, [new FeedCard(type: FeedCard::CAUGHT_UP, domId: 'feed-caught-up', at: $seenUntil, extra: ['seen' => true])]);

                return ['cards' => $cards, 'settled' => true];
            }
        }

        return ['cards' => $cards, 'settled' => false];
    }

    public static function localDay(DateTimeImmutable $at, DateTimeZone $zone): DateTimeImmutable
    {
        return $at->setTimezone($zone)->setTime(0, 0);
    }

    private function single(FeedRow $row, string $reason): FeedCard
    {
        $type = match ($row->kind) {
            FeedEventKind::Listing => FeedCard::LISTING,
            FeedEventKind::RoundResults => FeedCard::ROUND_RESULTS,
            default => FeedCard::FINISH,
        };

        return new FeedCard(type: $type, domId: 'feed-card-' . $row->id, at: $row->occurredAt, row: $row, reason: $reason);
    }

    /**
     * @param list<FeedRow> $leftovers
     */
    private function busyPlayer(string $hourKey, array $leftovers): null|FeedCard
    {
        $byActor = [];

        foreach ($leftovers as $row) {
            if ($row->actorId !== null && $row->actor?->isPrivate === false) {
                $byActor[$row->actorId][] = $row;
            }
        }

        uasort($byActor, static fn (array $a, array $b): int => count($b) <=> count($a));
        $rows = reset($byActor);

        if ($rows === false || count($rows) < self::BUSY_MIN_FINISHES) {
            return null;
        }

        return new FeedCard(type: FeedCard::BUSY, domId: 'feed-busy-' . $rows[0]->id, at: $rows[0]->occurredAt, rows: $rows, extra: ['hour' => $hourKey]);
    }

    /**
     * @param list<FeedRow> $leftovers
     */
    private function puzzleGroup(string $hourKey, array $leftovers): null|FeedCard
    {
        $byPuzzle = [];

        foreach ($leftovers as $row) {
            if ($row->puzzleId !== null) {
                $byPuzzle[$row->puzzleId][] = $row;
            }
        }

        $best = null;
        $bestPeople = 0;

        foreach ($byPuzzle as $rows) {
            $people = array_sum(array_map(static fn (FeedRow $row): int => $row->peopleCount(), $rows));

            if ($people >= self::GROUP_MIN_PEOPLE && $people > $bestPeople) {
                $best = $rows;
                $bestPeople = $people;
            }
        }

        if ($best === null) {
            return null;
        }

        return new FeedCard(
            type: FeedCard::PUZZLE_GROUP,
            domId: 'feed-group-' . str_replace(' ', '-', $hourKey) . '-' . $best[0]->puzzleId,
            at: $best[0]->occurredAt,
            rows: $best,
            extra: ['hour' => $hourKey],
        );
    }

    private static function cappedOrder(FeedCard $card): int
    {
        return match ($card->type) {
            FeedCard::FINISH => 0,
            FeedCard::BUSY, FeedCard::PUZZLE_GROUP => 1,
            default => 2,
        };
    }
}
