<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\HomeFeed;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCandidate;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPlanContext;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\HomeFeed\FeedViewerSets;
use SpeedPuzzling\Web\Services\HomeFeed\FeedScore;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\FeedFacts;
use SpeedPuzzling\Web\Value\FeedWeight;

/**
 * The "Balanced" score (docs/features/home-feed/ranking.md): each weight, a first try alone is nothing, a bare rank 1
 * without 10 solvers is nothing, "you" is capped at 60 and says nothing about a masked actor, a big country counts less
 */
final class FeedScoreTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-0000-0000-0000000000f1';
    private const string ACTOR = '018d0000-0000-0000-0000-0000000000a1';

    public function testNotableFacts(): void
    {
        $score = new FeedScore();
        $preferences = new FeedPreferences();

        self::assertSame(FeedScore::PUZZLE_RECORD, $score->notability(self::row(new FeedFacts(rank: 1, of: 12, puzzleRecord: true)), $preferences));
        self::assertSame(FeedScore::MILESTONE, $score->notability(self::row(new FeedFacts(nthResult: 100)), $preferences));
        self::assertSame(FeedScore::FIRST_OF_PIECES + FeedScore::PIECES_1000, $score->notability(self::row(new FeedFacts(firstOfPieces: 1000), pieces: 1000), $preferences));
        // A personal best 20 % faster: 25 + the gain, at most 15
        self::assertSame(25 + 15, $score->notability(self::row(new FeedFacts(pbPrevious: 1250), seconds: 1000), $preferences));
        self::assertSame(25 + 4, $score->notability(self::row(new FeedFacts(pbPrevious: 1045), seconds: 1000), $preferences));
        self::assertSame(20, $score->notability(self::row(new FeedFacts(rank: 2, of: 10)), $preferences));
        self::assertSame(FeedScore::TOP_TEN_PERCENT, $score->notability(self::row(new FeedFacts(rank: 4, of: 40)), $preferences));
        self::assertSame(FeedScore::OWN_TIME_BEATEN, $score->notability(self::row(new FeedFacts(ownBestPrevious: 1200), seconds: 1000), $preferences));
        self::assertSame(0, $score->notability(self::row(new FeedFacts(ownBestPrevious: 1050), seconds: 1000), $preferences));
        self::assertSame(FeedScore::BRAND_BIG, $score->notability(self::row(new FeedFacts(nthOfBrand: 100)), $preferences));
        self::assertSame(FeedScore::AT_EVENT, $score->notability(self::row(new FeedFacts(), atEvent: true), $preferences));
        self::assertSame(FeedScore::PIECES_2000, $score->notability(self::row(new FeedFacts(), pieces: 2000), $preferences));
    }

    public function testAFirstTryOrABareRankAloneIsNothing(): void
    {
        $score = new FeedScore();
        $preferences = new FeedPreferences();

        self::assertSame(0, $score->notability(self::row(new FeedFacts(firstTry: true)), $preferences));
        // Rank 1 of 5: no record, no top 3 of 10+
        self::assertSame(0, $score->notability(self::row(new FeedFacts(rank: 1, of: 5)), $preferences));
        // Next to another fact a first try adds 3
        self::assertSame(20 + FeedScore::FIRST_TRY, $score->notability(self::row(new FeedFacts(rank: 2, of: 10, firstTry: true)), $preferences));
    }

    public function testSwitchedOffKindsEarnNothing(): void
    {
        $score = new FeedScore();
        $off = new FeedPreferences(kinds: ['records' => false, 'milestones' => false]);

        self::assertSame(0, $score->notability(self::row(new FeedFacts(rank: 1, of: 12, puzzleRecord: true)), $off));
        self::assertSame(0, $score->notability(self::row(new FeedFacts(nthResult: 100)), $off));
        self::assertSame(0, $score->notability(self::row(new FeedFacts(pbPrevious: 2000), seconds: 1000), $off));
    }

    public function testYouIsCappedAndSilentAboutAMaskedActor(): void
    {
        $score = new FeedScore();
        $context = new FeedPlanContext(
            viewerId: self::VIEWER,
            viewerCountry: 'CZ',
            sets: new FeedViewerSets(solved: ['p1' => 2400], partners: [self::ACTOR => true], wishlist: ['p1' => true], piecesFrom: 500, piecesTo: 1000),
        );

        // 30 + 15 + 15 + 8 + 4 = 72 → 60
        self::assertSame(FeedScore::RELATIONSHIP_CAP, $score->relationship(self::row(new FeedFacts(), country: 'cz'), $context));
        self::assertSame(0, $score->relationship(self::row(new FeedFacts(), country: 'cz', masked: true), $context));
        self::assertSame(0, $score->relationship(self::row(new FeedFacts()), new FeedPlanContext()), 'A guest has no "you"');

        // Solved too + usual pieces
        $plain = self::row(new FeedFacts(), actor: '018d0000-0000-0000-0000-0000000000a9');
        self::assertSame(FeedScore::SOLVED_TOO + FeedScore::ON_WISHLIST + FeedScore::USUAL_PIECES, $score->relationship($plain, $context));
    }

    public function testABigCountryCountsLessAndARareOneIsNews(): void
    {
        $score = new FeedScore();
        $row = self::row(new FeedFacts(), country: 'us', actor: '018d0000-0000-0000-0000-0000000000a9', puzzle: 'other', pieces: 3000);

        self::assertSame(FeedScore::YOUR_COUNTRY, $score->relationship($row, new FeedPlanContext(viewerId: self::VIEWER, viewerCountry: 'us')));
        self::assertSame(FeedScore::YOUR_BIG_COUNTRY, $score->relationship($row, new FeedPlanContext(viewerId: self::VIEWER, viewerCountry: 'us', bigCountries: ['us' => true])));
        self::assertSame(FeedScore::RARE_COUNTRY, $score->novelty($row, new FeedPlanContext(rareCountries: ['us' => true])));
        self::assertSame(FeedScore::PHOTO, $score->photo(self::row(new FeedFacts(), photo: true)));
    }

    public function testTheEffectiveWeightFollowsTheSwitches(): void
    {
        $record = new FeedFacts(rank: 1, of: 12, puzzleRecord: true);
        self::assertSame(FeedWeight::RARE, FeedScore::effectiveWeight($record, FeedWeight::RARE, false, new FeedPreferences()));
        self::assertSame(FeedWeight::PLAIN, FeedScore::effectiveWeight($record, FeedWeight::RARE, false, new FeedPreferences(kinds: ['records' => false])));
        self::assertSame(FeedWeight::CARD, FeedScore::effectiveWeight(new FeedFacts(), FeedWeight::PLAIN, true, new FeedPreferences()));
        self::assertSame(FeedWeight::PLAIN, FeedScore::effectiveWeight(new FeedFacts(), FeedWeight::PLAIN, true, new FeedPreferences(kinds: ['photos' => false])));
    }

    private static function row(FeedFacts $facts, null|int $seconds = 1000, int $pieces = 500, bool $atEvent = false, null|string $country = null, bool $masked = false, string $actor = self::ACTOR, string $puzzle = 'p1', bool $photo = false): FeedCandidate
    {
        return new FeedCandidate(
            id: '018d0000-0000-7000-8000-000000000001',
            kind: FeedEventKind::Finish,
            occurredAt: new DateTimeImmutable('2026-12-06 18:00:00'),
            weight: FeedWeight::of($facts, $seconds, $atEvent),
            facts: $facts,
            actorId: $actor,
            actorMasked: $masked,
            participantIds: [$actor],
            actorCountry: $country,
            piecesCount: $pieces,
            puzzleId: $puzzle,
            seconds: $seconds,
            people: 1,
            hasPhoto: $photo,
            atEvent: $atEvent,
        );
    }
}
