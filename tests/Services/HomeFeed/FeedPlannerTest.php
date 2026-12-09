<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\HomeFeed;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlan;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlannedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Services\HomeFeed\FeedAssembler;
use SpeedPuzzling\Web\Services\HomeFeed\FeedPlanner;
use SpeedPuzzling\Web\Services\HomeFeed\FeedScore;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The "Balanced" plan of the All chip (docs/features/home-feed/ranking.md), on a replay-like day: production's volume
 * per UTC hour, binge players, records, personal bests, photos and new puzzlers in production's shares (the replay of
 * 5-8 December 2026 behind the proposal, sim.py). Pinned: no clock, every row exactly once, pages at block edges, lifts
 * bounded, nothing crosses the seen mark, the diversity pass, sessions and streaks, slots by volume, leftovers per
 * 2-hour block, one new puzzler per block and 60-120 cards a day.
 */
final class FeedPlannerTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-7000-8000-00000000f001';
    private const string FOLLOWED = '018d0000-0000-7000-8000-00000000f002';
    // Finishes per UTC hour of a replayed weekend day (p10 22, median 40, max 154 on production)
    private const array HOURLY = [40, 34, 28, 24, 22, 23, 26, 30, 36, 40, 44, 46, 48, 52, 58, 64, 72, 82, 96, 120, 154, 110, 70, 50];
    private const string DAY = '2026-12-06';

    public function testTheSamePlanWhateverTheOrderAndWhenever(): void
    {
        $rows = self::day();
        $context = self::viewer();
        $planner = new FeedPlanner(new FeedScore());

        $first = self::shape($planner->plan($rows, $context)->all());
        shuffle($rows);
        $second = self::shape($planner->plan($rows, $context)->all());

        self::assertSame($first, $second, 'The plan depends on the order of the rows.');
    }

    public function testEveryRowIsInExactlyOneCardAndThePagesEndAtBlockEdges(): void
    {
        $rows = self::day();
        $plan = (new FeedPlanner(new FeedScore()))->plan($rows, self::viewer(seen: new DateTimeImmutable(self::DAY . ' 17:10:00', new DateTimeZone('UTC'))));

        $seen = [];
        $edge = null;
        $pages = 0;

        do {
            // The first page takes about a screen and a half, the next ones 25 cards (HomeFeedReader)
            $budget = $edge === null ? FeedAssembler::FIRST_PAGE_CARDS : FeedAssembler::CARDS_PER_PAGE;
            $page = $plan->page($edge, $budget);
            $pages++;

            foreach ($page['cards'] as $card) {
                foreach ($card->rowIds as $id) {
                    self::assertArrayNotHasKey($id, $seen, 'A row twice');
                    $seen[$id] = true;
                }

                if ($edge !== null) {
                    self::assertLessThan($edge, $card->at, 'A card above the page edge');
                }

                self::assertNotNull($page['bottom']);
                self::assertGreaterThanOrEqual($page['bottom'], $card->blockStart, 'A card below the page edge');
            }

            if ($page['more']) {
                $pageRows = array_sum(array_map(static fn (FeedPlannedCard $card): int => count($card->rowIds), $page['cards']));
                self::assertTrue(count($page['cards']) >= $budget || $pageRows >= FeedPlan::MAX_ROWS_PER_PAGE, 'A page ended before its budget');
                self::assertNotNull($page['bottom']);
                self::assertSame(0, $page['bottom']->getTimestamp() % FeedPlanner::BLOCK_SECONDS, 'A page ends at a 2-hour block edge');
            }

            $edge = $page['bottom'];
        } while ($page['more'] && $pages < 50);

        self::assertCount(count($rows), $seen, 'A row missing from every page');
        self::assertGreaterThan(2, $pages);
    }

    public function testCardsRiseAboveNewerOnesByTheirLiftAtMostAndNeverAcrossTheSeenMark(): void
    {
        $seenUntil = new DateTimeImmutable(self::DAY . ' 17:10:00', new DateTimeZone('UTC'));
        $plan = (new FeedPlanner(new FeedScore()))->plan(self::day(), self::viewer(seen: $seenUntil));
        $cards = $plan->all();

        // The new part, then the seen part
        $firstSeen = null;

        foreach ($cards as $index => $card) {
            if ($card->isNew === false) {
                $firstSeen ??= $index;
            } else {
                self::assertNull($firstSeen, 'A new card under the seen part');
            }

            // Multi-row cards are cut at the mark: the newest row decides for all
            self::assertSame($card->isNew, $card->at > $seenUntil);
        }

        // Before the diversity pass: a card sits above a newer one by its lift at most
        foreach ([true, false] as $part) {
            $sorted = FeedPlan::sorted(array_values(array_filter($cards, static fn (FeedPlannedCard $card): bool => $card->isNew === $part)));

            foreach ($sorted as $i => $card) {
                foreach (array_slice($sorted, $i + 1) as $below) {
                    self::assertLessThanOrEqual(60 * $card->lift, $below->at->getTimestamp() - $card->at->getTimestamp(), 'A lift beyond its bound');
                }
            }

            self::assertLessThanOrEqual(FeedPlanner::LIFT_PERSONAL, max([0, ...array_map(static fn (FeedPlannedCard $card): int => $card->lift, $sorted)]));
        }
    }

    public function testNeverThreeOfOnePlayerInARowNorTwoOfOnePuzzleSideBySide(): void
    {
        $cards = (new FeedPlanner(new FeedScore()))->plan(self::day(), self::viewer())->all();
        $violations = 0;

        foreach ($cards as $i => $card) {
            if ($i >= 2 && $card->actorId !== null && $card->actorId === $cards[$i - 1]->actorId && $card->actorId === $cards[$i - 2]->actorId) {
                $violations++;
            }

            if ($i >= 1 && $card->puzzleId !== null && $card->puzzleId === $cards[$i - 1]->puzzleId) {
                $violations++;
            }
        }

        self::assertSame(0, $violations);

        // The pass itself: a run of three is broken by the next card that fits
        $run = [self::card('a', 'p1', 100), self::card('a', 'p2', 90), self::card('a', 'p3', 80), self::card('b', 'p4', 70)];
        self::assertSame(['a', 'a', 'b', 'a'], array_map(static fn (FeedPlannedCard $card): null|string => $card->actorId, FeedPlan::diversify($run)));
    }

    public function testABingeIsOneBusyCardAndARecordStreakOneStreak(): void
    {
        $rows = [];

        // A followed player's 5 finishes 10 minutes apart in one block
        for ($i = 0; $i < 5; $i++) {
            $rows[] = self::row(sprintf('%02d', $i), '18:' . sprintf('%02d', 50 - 10 * $i) . ':00', self::FOLLOWED, 'f' . $i);
        }

        // Somebody's 4 puzzle records in one block
        for ($i = 0; $i < 4; $i++) {
            $rows[] = self::row('r' . $i, '19:' . sprintf('%02d', 40 - 10 * $i) . ':00', '018d0000-0000-7000-8000-0000000000e1', 'r' . $i, new FeedFacts(rank: 1, of: 15, puzzleRecord: true));
        }

        $cards = (new FeedPlanner(new FeedScore()))->plan($rows, self::viewer())->all();
        $byReason = [];

        foreach ($cards as $card) {
            $byReason[$card->type . ':' . $card->reason][] = count($card->rowIds);
        }

        self::assertSame([5], $byReason['busy:followed'] ?? null);
        self::assertSame([4], $byReason['busy:rare'] ?? null);
        self::assertCount(2, $cards);
    }

    public function testASessionAcrossTheSeenMarkIsCutThere(): void
    {
        $rows = [];

        for ($i = 0; $i < 6; $i++) {
            $rows[] = self::row(sprintf('%02d', $i), '18:' . sprintf('%02d', 55 - 10 * $i) . ':00', self::FOLLOWED, 'f' . $i);
        }

        $cards = (new FeedPlanner(new FeedScore()))->plan($rows, self::viewer(seen: new DateTimeImmutable(self::DAY . ' 18:27:00', new DateTimeZone('UTC'))))->all();

        self::assertSame([[true, 3], [false, 3]], array_map(static fn (FeedPlannedCard $card): array => [$card->isNew, count($card->rowIds)], $cards));
    }

    public function testSlotsFollowTheHoursVolume(): void
    {
        self::assertSame(1, FeedPlanner::slots(22));
        self::assertSame(2, FeedPlanner::slots(40));
        self::assertSame(3, FeedPlanner::slots(154));

        $plan = (new FeedPlanner(new FeedScore()))->plan(self::day(), new FeedPlanContext());
        $best = [];

        foreach ($plan->all() as $card) {
            if ($card->reason === FeedCard::REASON_BEST) {
                $hour = (int) $card->at->format('G');
                $best[$hour] = ($best[$hour] ?? 0) + 1;
            }
        }

        foreach ($best as $hour => $count) {
            self::assertLessThanOrEqual(FeedPlanner::slots(self::HOURLY[$hour]), $count, "Hour {$hour}");
        }
    }

    public function testLeftoversAreOneMoreCardPerBlockAndADayFitsTheBudget(): void
    {
        $plan = (new FeedPlanner(new FeedScore()))->plan(self::day(), new FeedPlanContext());
        $more = [];
        $newPuzzlers = [];
        $types = [];

        foreach ($plan->all() as $card) {
            $types[$card->type . ':' . $card->reason] = ($types[$card->type . ':' . $card->reason] ?? 0) + 1;

            if ($card->type === FeedCard::MORE) {
                $more[$card->blockStart->getTimestamp()] = ($more[$card->blockStart->getTimestamp()] ?? 0) + 1;
            }

            if ($card->reason === FeedCard::REASON_NEW_PUZZLER) {
                $newPuzzlers[$card->blockStart->getTimestamp()] = ($newPuzzlers[$card->blockStart->getTimestamp()] ?? 0) + 1;
            }
        }

        self::assertCount(12, $more, 'One "N more" per 2-hour block: 12 a day');
        self::assertSame([1], array_values(array_unique($more)));
        self::assertNotEmpty($newPuzzlers);
        self::assertSame([1], array_values(array_unique($newPuzzlers)), 'At most one new puzzler per block');

        $cards = $plan->cardCount();
        self::assertGreaterThanOrEqual(60, $cards, json_encode($types, JSON_THROW_ON_ERROR));
        self::assertLessThanOrEqual(120, $cards, json_encode($types, JSON_THROW_ON_ERROR));
    }

    public function testASingleWeakFinishIsAOneRowMoreCardNeverItsOwn(): void
    {
        $cards = (new FeedPlanner(new FeedScore()))->plan([self::row('w1', '18:10:00', '018d0000-0000-7000-8000-0000000000b1', 'w1')], new FeedPlanContext())->all();

        self::assertCount(1, $cards);
        self::assertSame(FeedCard::MORE, $cards[0]->type);
    }

    public function testAPrivateNewcomerGetsNoCardAndAFirstResultOnlyOne(): void
    {
        $rows = [
            self::row('n1', '18:50:00', '018d0000-0000-7000-8000-0000000000d1', 'n1', new FeedFacts(firstResult: true)),
            self::row('n2', '18:40:00', '018d0000-0000-7000-8000-0000000000d2', 'n2', new FeedFacts(firstResult: true)),
            self::row('n3', '18:30:00', '018d0000-0000-7000-8000-0000000000d3', 'n3', new FeedFacts(firstResult: true), masked: true),
        ];

        $cards = (new FeedPlanner(new FeedScore()))->plan($rows, new FeedPlanContext())->all();
        $newcomers = array_values(array_filter($cards, static fn (FeedPlannedCard $card): bool => $card->reason === FeedCard::REASON_NEW_PUZZLER));

        self::assertCount(1, $newcomers);
        self::assertNotSame('n3', substr($newcomers[0]->firstRowId(), -2));
    }

    public function testYouSolvedItTooWinsTheHoursSlot(): void
    {
        $rows = [];

        for ($i = 0; $i < 10; $i++) {
            $rows[] = self::row(sprintf('%02d', $i), '18:' . sprintf('%02d', 50 - $i) . ':00', sprintf('018d0000-0000-7000-8000-0000000000%02d', $i), 'p' . $i, new FeedFacts(rank: 4, of: 40));
        }

        $context = self::viewer(sets: new FeedViewerSets(solved: ['p7' => 1800]));
        $best = array_values(array_filter((new FeedPlanner(new FeedScore()))->plan($rows, $context)->all(), static fn (FeedPlannedCard $card): bool => $card->reason === FeedCard::REASON_BEST));

        self::assertCount(1, $best, 'A quiet hour: one slot');
        self::assertSame('p7', $best[0]->puzzleId);
    }

    /**
     * @param list<FeedPlannedCard> $cards
     * @return list<string>
     */
    private static function shape(array $cards): array
    {
        return array_map(static fn (FeedPlannedCard $card): string => $card->type . ':' . $card->reason . ':' . implode(',', $card->rowIds), $cards);
    }

    private static function viewer(null|DateTimeImmutable $seen = null, FeedViewerSets $sets = new FeedViewerSets()): FeedPlanContext
    {
        return new FeedPlanContext(
            viewerId: self::VIEWER,
            followedIds: [self::FOLLOWED => true],
            viewerCountry: 'de',
            sets: $sets,
            seenUntil: $seen,
            bigCountries: ['us' => true, 'de' => true],
        );
    }

    /**
     * A replayed day: production's hourly volume, players with a binge, the shares of facts measured on 30 days
     *
     * @return list<FeedCandidate>
     */
    private static function day(): array
    {
        mt_srand(20261206);
        $countries = ['us', 'us', 'de', 'de', 'cz', 'gb', 'fr', 'pl', 'nl', 'es', 'ca', 'au', 'br', 'it', 'jp'];
        $rows = [];
        $serial = 0;

        foreach (self::HOURLY as $hour => $count) {
            for ($i = 0; $i < $count; $i++) {
                $serial++;
                // A tenth of the finishes come from ten binge players, the rest from 600 others
                $actor = mt_rand(1, 10) === 1 ? mt_rand(1, 10) : mt_rand(11, 610);
                $seconds = mt_rand(600, 7200);
                $roll = mt_rand(1, 1000);
                $facts = match (true) {
                    $roll <= 13 => new FeedFacts(rank: 1, of: mt_rand(10, 40), puzzleRecord: true),
                    $roll <= 23 => new FeedFacts(nthResult: 100),
                    $roll <= 150 => new FeedFacts(pbPrevious: (int) ($seconds * 1.08)),
                    $roll <= 186 => new FeedFacts(rank: 2, of: 14),
                    $roll <= 240 => new FeedFacts(rank: 5, of: 60),
                    $roll <= 400 => new FeedFacts(ownBestPrevious: (int) ($seconds * 1.15)),
                    $roll <= 408 => new FeedFacts(firstResult: true),
                    default => new FeedFacts(),
                };
                $facts = new FeedFacts(
                    rank: $facts->rank,
                    of: $facts->of,
                    puzzleRecord: $facts->puzzleRecord,
                    pbPrevious: $facts->pbPrevious,
                    ownBestPrevious: $facts->ownBestPrevious,
                    firstTry: mt_rand(1, 100) <= 53,
                    nthResult: $facts->nthResult,
                    firstResult: $facts->firstResult,
                );
                $actorId = sprintf('018d0000-0000-7000-8000-%012d', $actor);

                $rows[] = new FeedCandidate(
                    id: sprintf('018d0000-0000-7000-9000-%012d', $serial),
                    kind: FeedEventKind::Finish,
                    occurredAt: new DateTimeImmutable(sprintf('%s %02d:%02d:%02d', self::DAY, $hour, mt_rand(0, 59), mt_rand(0, 59)), new DateTimeZone('UTC')),
                    weight: FeedWeight::of($facts, $seconds, false),
                    facts: $facts,
                    actorId: $actorId,
                    actorMasked: false,
                    participantIds: [$actorId],
                    actorCountry: $countries[$actor % count($countries)],
                    piecesCount: [500, 500, 1000, 1000, 300, 1500, 2000][mt_rand(0, 6)],
                    puzzleId: 'puzzle-' . mt_rand(1, 700),
                    seconds: $seconds,
                    people: 1,
                    hasPhoto: mt_rand(1, 100) <= 16,
                );
            }
        }

        return $rows;
    }

    private static function row(string $suffix, string $time, string $actor, string $puzzle, FeedFacts $facts = new FeedFacts(), bool $masked = false): FeedCandidate
    {
        return new FeedCandidate(
            id: '018d0000-0000-7000-a000-0000000000' . str_pad($suffix, 2, '0', STR_PAD_LEFT),
            kind: FeedEventKind::Finish,
            occurredAt: new DateTimeImmutable(self::DAY . ' ' . $time, new DateTimeZone('UTC')),
            weight: FeedWeight::of($facts, 1800, false),
            facts: $facts,
            actorId: $actor,
            actorMasked: $masked,
            participantIds: [$actor],
            actorCountry: 'gb',
            piecesCount: 500,
            puzzleId: $puzzle,
            seconds: 1800,
            people: 1,
            hasPhoto: false,
        );
    }

    private static function card(string $actor, string $puzzle, int $minute): FeedPlannedCard
    {
        $at = new DateTimeImmutable(self::DAY . ' 18:00:00', new DateTimeZone('UTC'));

        return new FeedPlannedCard(FeedCard::FINISH, [$actor . $puzzle], $at->modify("+{$minute} seconds"), FeedCard::REASON_BEST, 0, $at, true, $actor, $puzzle);
    }
}
