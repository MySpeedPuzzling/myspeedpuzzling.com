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
use SpeedPuzzling\Web\Services\HomeFeed\FeedPlanner;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The All chip most recent first (Jan 2026-12-09, docs/features/home-feed/ranking.md "Most recent first"), on a
 * replay-like day at production's hourly volume: every finish is shown, in time order; only a player's session (3+
 * close together) and one puzzle's finishes by 3+ people are grouped, at the moment of their newest row; no clock;
 * pages are a keyset over the cards - every row once
 */
final class FeedPlannerTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-7000-8000-00000000f001';
    private const string FOLLOWED = '018d0000-0000-7000-8000-00000000f002';
    // Finishes per UTC hour of a replayed weekend day (p10 22, median 40, max 154 on production)
    private const array HOURLY = [40, 34, 28, 24, 22, 23, 26, 30, 36, 40, 44, 46, 48, 52, 58, 64, 72, 82, 96, 120, 154, 110, 70, 50];
    private const string DAY = '2026-12-06';

    public function testTheSameCardsWhateverTheOrderOfTheRows(): void
    {
        $rows = self::day();
        $planner = new FeedPlanner();

        $first = self::shape($planner->plan($rows, self::viewer())->cards);
        shuffle($rows);

        self::assertSame($first, self::shape($planner->plan($rows, self::viewer())->cards));
    }

    public function testMostRecentFirstAndEveryFinishShown(): void
    {
        $rows = self::day();
        $cards = (new FeedPlanner())->plan($rows, self::viewer())->cards;

        // Strictly by the newest row's moment - no lift, nothing picked
        for ($i = 1, $count = count($cards); $i < $count; $i++) {
            self::assertGreaterThanOrEqual($cards[$i]->at, $cards[$i - 1]->at, 'A card above a newer one');
        }

        $shown = array_merge([], ...array_map(static fn (FeedPlannedCard $card): array => $card->rowIds, $cards));
        self::assertCount(count($rows), $shown);
        self::assertCount(count($rows), array_unique($shown), 'A row twice');
        self::assertSame([], array_values(array_filter($cards, static fn (FeedPlannedCard $card): bool => $card->type === FeedCard::MORE)), 'No "N more" hides finishes');
    }

    public function testPagesAreAKeysetOverTheCards(): void
    {
        $rows = self::day();
        $plan = (new FeedPlanner())->plan($rows, self::viewer());
        $seen = [];
        $afterAt = null;
        $afterId = null;
        $pages = 0;

        do {
            $page = $plan->page($afterAt, $afterId, 25);
            $pages++;
            $rowsOnPage = 0;

            foreach ($page['cards'] as $card) {
                foreach ($card->rowIds as $id) {
                    self::assertArrayNotHasKey($id, $seen, 'A row on two pages');
                    $seen[$id] = true;
                }

                $rowsOnPage += count($card->rowIds);
            }

            self::assertLessThanOrEqual(25, count($page['cards']));
            self::assertTrue($rowsOnPage <= FeedPlan::MAX_ROWS_PER_PAGE || count($page['cards']) === 1, 'A page over its rows');
            $afterAt = $page['last']?->at;
            $afterId = $page['last']?->firstRowId();
        } while ($page['more'] && $pages < 200);

        self::assertCount(count($rows), $seen, 'A row on no page');
    }

    public function testASessionIsOneBusyCardAtItsNewestFinish(): void
    {
        $rows = [];

        // Somebody's 4 finishes 10 minutes apart, and one more 2 hours earlier (another session)
        for ($i = 0; $i < 4; $i++) {
            $rows[] = self::row('s' . $i, '18:' . sprintf('%02d', 50 - 10 * $i) . ':00', '018d0000-0000-7000-8000-0000000000e1', 'p' . $i);
        }

        $rows[] = self::row('s9', '16:00:00', '018d0000-0000-7000-8000-0000000000e1', 'p9');
        // Somebody else in between
        $rows[] = self::row('x1', '18:35:00', '018d0000-0000-7000-8000-0000000000e2', 'px');

        $cards = (new FeedPlanner())->plan($rows, new FeedPlanContext())->cards;

        self::assertSame([[FeedCard::BUSY, 4, '18:50'], [FeedCard::FINISH, 1, '18:35'], [FeedCard::FINISH, 1, '16:00']], array_map(
            static fn (FeedPlannedCard $card): array => [$card->type, count($card->rowIds), $card->at->format('H:i')],
            $cards,
        ));
    }

    public function testOnePuzzleOfThreeResultsIsAGroupAndTwoAreNot(): void
    {
        $rows = [
            self::row('a1', '18:40:00', '018d0000-0000-7000-8000-0000000000a1', 'shared'),
            self::row('a2', '18:30:00', '018d0000-0000-7000-8000-0000000000a2', 'shared'),
            self::row('a3', '18:10:00', '018d0000-0000-7000-8000-0000000000a3', 'shared'),
            self::row('b1', '18:20:00', '018d0000-0000-7000-8000-0000000000b1', 'pair-only'),
            self::row('b2', '18:15:00', '018d0000-0000-7000-8000-0000000000b2', 'pair-only'),
        ];

        $cards = (new FeedPlanner())->plan($rows, new FeedPlanContext())->cards;

        self::assertSame([FeedCard::PUZZLE_GROUP, FeedCard::FINISH, FeedCard::FINISH], array_map(static fn (FeedPlannedCard $card): string => $card->type, $cards));
        self::assertSame('18:40', $cards[0]->at->format('H:i'));
        self::assertCount(3, $cards[0]->rowIds);
    }

    public function testOnePairOrTeamResultIsNeverAGroup(): void
    {
        // One team result of 4 people (Jan 2026-12-09: "4 puzzlers … +3" over one row)
        $team = self::row('t1', '15:56:00', '018d0000-0000-7000-8000-0000000000d1', 'inside-out', people: 4);
        // And one pair result plus one solo on another puzzle: 3 people, 2 results
        $pair = self::row('t2', '15:40:00', '018d0000-0000-7000-8000-0000000000d2', 'other', people: 2);
        $solo = self::row('t3', '15:30:00', '018d0000-0000-7000-8000-0000000000d3', 'other');

        $cards = (new FeedPlanner())->plan([$team, $pair, $solo], new FeedPlanContext())->cards;

        self::assertSame([FeedCard::FINISH, FeedCard::FINISH, FeedCard::FINISH], array_map(static fn (FeedPlannedCard $card): string => $card->type, $cards));
    }

    public function testThreeResultsOneOfThemAPairAreAGroupOfThree(): void
    {
        $rows = [
            self::row('g1', '18:40:00', '018d0000-0000-7000-8000-0000000000a1', 'shared', people: 2),
            self::row('g2', '18:30:00', '018d0000-0000-7000-8000-0000000000a2', 'shared'),
            self::row('g3', '18:10:00', '018d0000-0000-7000-8000-0000000000a3', 'shared'),
        ];

        $cards = (new FeedPlanner())->plan($rows, new FeedPlanContext())->cards;

        self::assertCount(1, $cards);
        self::assertSame(FeedCard::PUZZLE_GROUP, $cards[0]->type);
        self::assertCount(3, $cards[0]->rowIds, 'The group holds its 3 results');
    }

    public function testFactsAndPeopleOnlyDecorate(): void
    {
        $rows = [
            self::row('r1', '18:00:00', '018d0000-0000-7000-8000-0000000000c1', 'p1', new FeedFacts(rank: 1, of: 20, puzzleRecord: true)),
            self::row('f1', '17:00:00', self::FOLLOWED, 'p2'),
            self::row('n1', '18:30:00', '018d0000-0000-7000-8000-0000000000c2', 'p3', new FeedFacts(firstResult: true)),
            self::row('o1', '16:00:00', self::VIEWER, 'p4'),
            self::row('m1', '18:45:00', '018d0000-0000-7000-8000-0000000000c3', 'p5', masked: true),
        ];

        $cards = (new FeedPlanner())->plan($rows, self::viewer())->cards;

        self::assertSame(
            ['18:45 chip', '18:30 new_puzzler', '18:00 rare', '17:00 followed', '16:00 own'],
            array_map(static fn (FeedPlannedCard $card): string => $card->at->format('H:i') . ' ' . $card->reason, $cards),
        );
        self::assertNull($cards[0]->actorId, 'A masked actor carries no id');
    }

    /**
     * @param list<FeedPlannedCard> $cards
     * @return list<string>
     */
    private static function shape(array $cards): array
    {
        return array_map(static fn (FeedPlannedCard $card): string => $card->type . ':' . $card->reason . ':' . implode(',', $card->rowIds), $cards);
    }

    private static function viewer(): FeedPlanContext
    {
        return new FeedPlanContext(viewerId: self::VIEWER, followedIds: [self::FOLLOWED => true]);
    }

    /**
     * A replayed day: production's hourly volume, a tenth of the finishes from ten binge players
     *
     * @return list<FeedCandidate>
     */
    private static function day(): array
    {
        mt_srand(20261206);
        $rows = [];
        $serial = 0;

        foreach (self::HOURLY as $hour => $count) {
            for ($i = 0; $i < $count; $i++) {
                $serial++;
                $actor = mt_rand(1, 10) === 1 ? mt_rand(1, 10) : mt_rand(11, 610);
                $actorId = sprintf('018d0000-0000-7000-8000-%012d', $actor);
                $facts = mt_rand(1, 1000) <= 13 ? new FeedFacts(rank: 1, of: 20, puzzleRecord: true) : new FeedFacts(firstTry: mt_rand(1, 100) <= 53);

                $rows[] = new FeedCandidate(
                    id: sprintf('018d0000-0000-7000-9000-%012d', $serial),
                    kind: FeedEventKind::Finish,
                    occurredAt: new DateTimeImmutable(sprintf('%s %02d:%02d:%02d', self::DAY, $hour, mt_rand(0, 59), mt_rand(0, 59)), new DateTimeZone('UTC')),
                    weight: FeedWeight::of($facts, 1800, false),
                    facts: $facts,
                    actorId: $actorId,
                    actorMasked: false,
                    participantIds: [$actorId],
                    actorCountry: 'de',
                    piecesCount: 500,
                    puzzleId: 'puzzle-' . mt_rand(1, 300),
                    seconds: 1800,
                    people: 1,
                    hasPhoto: false,
                );
            }
        }

        return $rows;
    }

    private static function row(string $suffix, string $time, string $actor, string $puzzle, FeedFacts $facts = new FeedFacts(), bool $masked = false, int $people = 1): FeedCandidate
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
            people: $people,
            hasPhoto: false,
        );
    }
}
