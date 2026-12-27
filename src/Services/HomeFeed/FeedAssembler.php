<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedRow;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedMoment;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * Turns feed rows into cards (docs/features/home-feed/phase-2-feed.md "Ordering and grouping"). PHP only, no SQL.
 * The All chip's cards come from FeedPlanner - the 24 hours and the earlier days alike, most recent first
 * (docs/features/home-feed/ranking.md); here: every other chip one card a row, and the one caught-up marker.
 */
final class FeedAssembler
{
    public const int CARDS_PER_PAGE = 25;

    /**
     * Every other chip: each row its own card, newest first
     *
     * @param list<FeedRow> $rows
     * @param list<string> $followedIds
     * @return list<FeedCard>
     */
    public function plain(array $rows, null|string $viewerId, array $followedIds, FeedChip $chip, FeedPreferences $preferences, FeedViewerSets $sets): array
    {
        return array_map(function (FeedRow $row) use ($viewerId, $followedIds, $chip, $preferences, $sets): FeedCard {
            $reason = FeedCard::REASON_CHIP;

            if ($row->kind === FeedEventKind::Finish) {
                $reason = match (true) {
                    $viewerId !== null && $row->involves($viewerId) => FeedCard::REASON_OWN,
                    $row->involvesAny($followedIds) => FeedCard::REASON_FOLLOWED,
                    $chip === FeedChip::Records => FeedCard::REASON_RARE,
                    default => FeedCard::REASON_CHIP,
                };
            }

            return $this->single($row, $reason, $viewerId, $preferences, $sets);
        }, $rows);
    }

    /**
     * Whether a finish is a big moment for this viewer: the fastest time on a puzzle with at least 10 solvers of its kind,
     * or a personal best - the record leads when it is both. None with "Records" switched off, for a relax solve,
     * and on a finish that shows photos (the photos are its big picture). Without a picture it is a low card
     */
    public static function momentOf(FeedRow $row, FeedPreferences $preferences): null|FeedMoment
    {
        if (
            $row->kind !== FeedEventKind::Finish
            || $row->seconds === null
            || $row->hasPhoto()
            || $preferences->isOn(FeedCardKind::Records) === false
        ) {
            return null;
        }

        $facts = $row->facts;

        if (
            $facts->puzzleRecord
            && ($facts->of ?? 0) >= FeedWeight::MIN_SOLVERS_RECORD
            // Rows written before 2026-12-23 also call the record holder's slower repeat a record
            && ($facts->prevBestSeconds === null || $row->seconds < $facts->prevBestSeconds)
        ) {
            return FeedMoment::Record;
        }

        return $facts->pbPrevious !== null ? FeedMoment::PersonalBest : null;
    }

    /**
     * The viewer's own best time on the puzzle of somebody else's finish
     *
     * @return array<string, int>
     */
    public static function viewerSecondsOf(FeedRow $row, null|string $viewerId, FeedViewerSets $sets): array
    {
        $seconds = $viewerId !== null && $row->kind === FeedEventKind::Finish && $row->involves($viewerId) === false
            ? $sets->bestSecondsOn($row->puzzleId)
            : null;

        return $seconds !== null ? ['viewer_seconds' => $seconds] : [];
    }

    /**
     * The same for a player's session of one puzzle only (FeedCard::isOnePuzzleAgain()); none on a session of several, and
     * none when the viewer took part in one of them
     *
     * @param list<FeedRow> $rows
     * @return array<string, int>
     */
    public static function viewerSecondsOfSession(array $rows, null|string $viewerId, FeedViewerSets $sets): array
    {
        if ($viewerId === null || count(FeedCard::byPuzzle($rows)) !== 1) {
            return [];
        }

        foreach ($rows as $row) {
            if ($row->involves($viewerId)) {
                return [];
            }
        }

        return self::viewerSecondsOf($rows[0], $viewerId, $sets);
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

    private function single(FeedRow $row, string $reason, null|string $viewerId, FeedPreferences $preferences, FeedViewerSets $sets): FeedCard
    {
        $type = match ($row->kind) {
            FeedEventKind::Listing => FeedCard::LISTING,
            FeedEventKind::RoundResults => FeedCard::ROUND_RESULTS,
            default => FeedCard::FINISH,
        };

        return new FeedCard(
            type: $type,
            domId: 'feed-card-' . $row->id,
            at: $row->occurredAt,
            row: $row,
            reason: $reason,
            extra: self::viewerSecondsOf($row, $viewerId, $sets),
            moment: self::momentOf($row, $preferences),
        );
    }
}
