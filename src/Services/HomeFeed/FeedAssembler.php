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
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * Turns feed rows into cards (docs/features/home-feed/phase-2-feed.md "Ordering and grouping"). PHP only, no SQL.
 * The All chip's last 24 hours come from FeedPlanner (most recent first, docs/features/home-feed/ranking.md); here:
 * earlier days as highlights (at most 12 cards a day), every other chip one card a row, and the one caught-up marker.
 */
final class FeedAssembler
{
    public const int CARDS_PER_PAGE = 25;
    public const int EARLIER_DAY_CARDS = 12;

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
        return self::weightFor($row->facts, $row->weight, $row->hasPhoto(), $preferences);
    }

    /**
     * The same from a row's parts (FeedPlanner reads narrow rows)
     */
    public static function weightFor(FeedFacts $facts, int $weight, bool $hasPhoto, FeedPreferences $preferences): int
    {
        if ($preferences->isOn(FeedCardKind::Milestones) === false && ($facts->isMilestone() || $facts->firstOfPieces !== null)) {
            $weight = $facts->puzzleRecord ? $weight : min($weight, FeedWeight::CARD);
        }

        if ($preferences->isOn(FeedCardKind::Records) === false && $facts->isRecordType()) {
            $weight = $facts->isMilestone() && $preferences->isOn(FeedCardKind::Milestones) ? $weight : FeedWeight::PLAIN;
        }

        if ($preferences->isOn(FeedCardKind::Photos) && $hasPhoto) {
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
}
