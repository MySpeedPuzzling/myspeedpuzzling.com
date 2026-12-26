<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleRedirect;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\CatalogueTestData;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\TagFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PuzzleDetailControllerTest extends WebTestCase
{
    use CatalogueTestData;

    /**
     * The blurred members-only teaser used to hold these invented values; Google indexed them as facts about
     * every puzzle and showed them as the search snippet.
     */
    private const array INVENTED_INSIGHT_VALUES = [
        'Challenging',
        '12% harder than average',
        '24 solves',
        'Medium confidence',
        '~48min',
        'Range: 35min - 64min',
        '1.3x',
        '1.5x',
        'Moderate',
    ];

    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
    }

    /**
     * "Pending proposal" (moderation in progress) is for signed-in players only (Jan, 2026-12-04). The guest page is the
     * one a shared cache may keep, so it must not carry the badge; a signed-in page is never shared-cacheable.
     * PUZZLE_500_01 has CHANGE_REQUEST_PENDING.
     */
    public function testPendingProposalBadgeIsShownToSignedInPlayersOnly(): void
    {
        $browser = self::createClient();
        $badge = 'a[href="/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/pending-proposals"]';

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter($badge), 'guest');
        self::assertStringNotContainsString('Pending proposal', (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('s-maxage=', (string) $browser->getResponse()->headers->get('Cache-Control'), 'the guest page is the shared-cacheable one');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter($badge), 'signed-in player');
        self::assertCount(1, $crawler->filter('#puzzleDetails ' . $badge), 'a player finds it in Details');
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertCount(1, $crawler->filter($badge), 'moderator');
        self::assertCount(1, $crawler->filter('.puzzle-head-pills ' . $badge), 'a moderator has it in the head');
    }

    public function testPendingProposalsAreForSignedInPlayersOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/pending-proposals';

        $browser->request('GET', $url);
        self::assertResponseRedirects();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[data-testid="pending-proposal"]')->count(), 'the pending change request is listed');
    }

    public function testPuzzleDetailShowsOffersSection(): void
    {
        $browser = self::createClient();

        // PUZZLE_500_01 has SELLSWAP_01 offer in fixtures
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertGreaterThan(0, OwnIconFinder::find($crawler, 'offer')->count());
    }

    public function testPuzzleDetailHidesOffersSectionWhenNoOffers(): void
    {
        $browser = self::createClient();

        // PUZZLE_1000_04 has no sell/swap items in fixtures
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $this->assertResponseIsSuccessful();
        // The offers card section should not be present (no card with the icon of an offer in its header)
        self::assertCount(0, OwnIconFinder::find($crawler->filter('.card-header'), 'offer'));
    }

    public function testPuzzleWithHiddenImageHasNoindexMeta(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_HIDDEN_IMAGE);

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
    }

    public function testNormalPuzzleHasIndexMeta(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertSame('index, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
    }

    public function testUnknownPuzzleReturns404(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle/' . Uuid::uuid7()->toString());

        $this->assertResponseStatusCodeSame(404);
    }

    public function testInvalidPuzzleIdReturns404(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle/not-a-uuid');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testMergedPuzzleRedirectsPermanentlyToSurvivor(): void
    {
        $browser = self::createClient();

        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $clock = $container->get(ClockInterface::class);

        $oldPuzzleId = Uuid::uuid7();
        $entityManager->persist(
            new PuzzleRedirect(
                id: Uuid::uuid7(),
                oldPuzzleId: $oldPuzzleId,
                survivorPuzzleId: Uuid::fromString(PuzzleFixture::PUZZLE_500_01),
                createdAt: $clock->now(),
            ),
        );
        $entityManager->flush();

        $browser->request('GET', '/en/puzzle/' . $oldPuzzleId->toString());

        $this->assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, 301);
    }

    public function testAnonymousInsightsTeaserHoldsNoInventedValues(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        foreach (self::INVENTED_INSIGHT_VALUES as $inventedValue) {
            self::assertStringNotContainsString($inventedValue, $html);
        }

        // The whole insights block - its toggle in the header and the collapse - stays out of snippets
        self::assertNotNull($crawler->filter('#puzzleInsights')->closest('div[data-nosnippet]'));
        self::assertCount(1, $crawler->filter('div[data-nosnippet] button[data-bs-target="#puzzleInsights"]'));

        // The teaser names what members get, shows only a text-free shape and keeps the call to action
        $teaser = $crawler->filter('#puzzleInsights');
        self::assertStringContainsString('Puzzle Difficulty', $teaser->text());
        self::assertStringContainsString('Memorability', $teaser->text());
        self::assertSame('', trim($teaser->filter('[aria-hidden="true"]')->text()));
        self::assertGreaterThan(0, $teaser->filter('[aria-hidden="true"] .members-preview')->count());
        self::assertCount(1, $teaser->filter('button[data-bs-target="#membersExclusiveModal"]'));
    }

    public function testSignedInPlayerWithoutMembershipGetsTheSameTeaser(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        foreach (self::INVENTED_INSIGHT_VALUES as $inventedValue) {
            self::assertStringNotContainsString($inventedValue, $html);
        }

        self::assertCount(1, $crawler->filter('#puzzleInsights button[data-bs-target="#membersExclusiveModal"]'));
    }

    public function testMemberSeesInsightsNotTheTeaser(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertNotNull($crawler->filter('#puzzleInsights')->closest('div[data-nosnippet]'));
        self::assertCount(0, $crawler->filter('#puzzleInsights [data-members-glass]'));
        self::assertCount(0, $crawler->filter('#puzzleInsights button[data-bs-target="#membersExclusiveModal"]'));
    }

    /**
     * A trait's words and its figure ("Score from 0 to 1" in the explanation speaks about it), one grey bar within the
     * trait's usual range; a trait nobody measured yet is not there
     */
    public function testAMemberReadsATraitInWordsWithItsFigure(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_difficulty
             SET memorability_score = 1.22, skill_sensitivity_score = 1.8, predictability_score = 0.71, box_dependence_score = 0.7, improvement_ceiling_score = NULL
             WHERE puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $traits = $crawler->filter('#puzzleInsights .progress-line');
        self::assertSame([
            ['Memorability', 'Somewhat easier on repeat', '1.2x', 'width: 42%'],
            ['Skill Sensitivity', 'Skill matters a lot', '1.8x', 'width: 100%'],
            ['Predictability', 'Somewhat predictable', '0.71', 'width: 58.6%'],
            ['Box Dependence', 'Box barely matters', '0.7x', 'width: 2%'],
        ], $traits->each(static fn (Crawler $trait): array => [
            $trait->filter('.progress-line__name')->text(),
            $trait->filter('.progress-line__words')->text(),
            $trait->filter('.progress-line__number')->text(),
            (string) $trait->filter('.progress-line__fill')->attr('style'),
        ]));
        self::assertCount(0, $crawler->filter('#puzzleInsights .progress-line--you'));
        self::assertMatchesRegularExpression('/^Based on \d+ qualified solvers · \w+ confidence$/', $crawler->filter('[data-testid="puzzle-difficulty-confidence"]')->text());
    }

    public function testMemberSeesTheirLikelyWindow(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();

        // PUZZLE_500_01: scored, solved once by PLAYER_WITH_STRIPE -> a personal prediction
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        // On the personal estimate card (docs/features/insights/estimates.md) - the Insights panel has none of its own
        self::assertCount(0, $crawler->filter('#puzzleInsights .prediction-window'));
        $card = $crawler->filter('[data-testid="estimate-card"]');
        self::assertCount(1, $card);
        self::assertMatchesRegularExpression('/^[\d:]+–[\d:]+ (min|h)$/', $card->filter('.range-bar__range')->text());
    }

    public function testActionMenuReturnButtonAndApprovalNoticeAreKeptOutOfSnippets(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '?return=/en/puzzle&return_title=Database');

        $this->assertResponseIsSuccessful();
        // Honoured on div/span/section only - so on the menu's wrapper, not on the ul; the same menu is in the header
        // and in the bar that replaces it on scroll
        self::assertCount(2, $crawler->filter('div.more-menu ul.dropdown-menu'));
        self::assertCount(2, $crawler->filter('div.more-menu[data-nosnippet] ul.dropdown-menu'));
        self::assertCount(1, $crawler->filter('div[data-nosnippet] a.btn[href="/en/puzzle"]'));
        // One way back at every width: in words on a phone, the round arrow in front of the trail from 576 px up
        self::assertCount(1, $crawler->filter('.d-sm-none a.btn[href="/en/puzzle"]'));
        $arrow = $crawler->filter('.page-crumbs.d-none.d-sm-flex:has(nav.puzzle-breadcrumb) > a.web-back');
        self::assertSame(['/en/puzzle', 'Back to Database', 'Back to Database'], [$arrow->attr('href'), $arrow->attr('aria-label'), $arrow->attr('title')]);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_UNAPPROVED);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('div[data-nosnippet] > .notice.is-waiting'));
    }

    /**
     * The notice "waiting for approval" leads admins and moderators straight to the puzzle's review - nobody else, and
     * not while a competition keeps the puzzle secret (the review answers 404 then)
     */
    public function testApprovalNoticeLinksTheReviewForAdminsAndModeratorsOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_UNAPPROVED;
        $link = '.notice.is-waiting a[href^="/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED . '"]';

        self::assertCount(0, $browser->request('GET', $url)->filter($link), 'guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $browser->request('GET', $url)->filter($link), 'player');

        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET moderator_since = :now WHERE id = :id', [
            'now' => TestClock::now()->format('Y-m-d H:i:s'),
            'id' => PlayerFixture::PLAYER_REGULAR,
        ]);
        self::assertCount(1, $browser->request('GET', $url)->filter($link), 'moderator');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', $url);
        self::assertCount(1, $crawler->filter($link), 'admin');
        self::assertSame('Review', trim($crawler->filter($link)->text()));

        $browser->click($crawler->filter($link)->link());
        $this->assertResponseIsSuccessful();

        foreach (['hide_until' => 'hide_image_until', 'hide_image_until' => 'hide_until'] as $column => $other) {
            $connection = self::getContainer()->get(Connection::class);
            $connection->executeStatement("UPDATE puzzle SET {$column} = :later, {$other} = NULL WHERE id = :id", [
                'later' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
                'id' => PuzzleFixture::PUZZLE_UNAPPROVED,
            ]);
            $crawler = $browser->request('GET', $url);
            $this->assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter($link), $column);
        }
    }

    public function testSummaryStatesThePublicFactsOfASolvedPuzzle(): void
    {
        $browser = self::createClient();
        $this->setSoloStatistics(PuzzleFixture::PUZZLE_500_01, count: 12, medianSeconds: 3725, fastestSeconds: 1666);

        // PUZZLE_500_01: Ravensburger, 500 pieces, product number RB-500-001, in WJPC 2024 and Czech Nationals 2024 rounds
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $summary = $crawler->filter('section.puzzle-summary');
        self::assertCount(1, $summary);

        // One sentence, then the codes and events as a list and the solves as a table - never one wall of text
        self::assertSame('Puzzle 1 is a 500-piece jigsaw puzzle by Ravensburger.', $summary->filter('p.puzzle-summary-intro')->text());
        self::assertSame(['Product number' => 'RB-500-001', 'Used at' => self::usedAtFact($summary)], self::summaryFacts($summary));
        // "Used at" lines (docs/features/events-page/high-frequency-series.md P24): the rounds, newest first
        self::assertSame([
            'Czech National Championship 2024 · <day> · Solo',
            'WJPC 2024 · <day> · Solo',
            'Moonlight Sprint League · Season One · <day> · Solo',
        ], self::usedAtLines($summary));
        self::assertSame([
            ['', 'Solves', 'Median', 'Fastest'],
            ['Solo', '12', '01:02:05', '00:27:46'],
        ], self::summaryTimes($summary));
        self::assertSame(
            [
                '/en/puzzle/brand/ravensburger',
                '/en/events/czech-nationals-2024#round-' . CompetitionRoundFixture::ROUND_CZECH_FINAL,
                '/en/events/wjpc-2024#round-' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
                '/en/series/moonlight-sprint-league/season-one#round-' . EventsPageFixture::ROUND_SPRINT_1,
            ],
            $summary->filter('a')->each(static fn (Crawler $link): null|string => $link->attr('href')),
        );

        // The summary sits at the bottom of the page, under the leaderboard - never above the puzzle's own content
        $html = (string) $browser->getResponse()->getContent();
        self::assertGreaterThan(strpos($html, 'id="puzzleInsights"'), strpos($html, 'class="puzzle-summary'));
        self::assertGreaterThan(strpos($html, 'custom-table'), strpos($html, 'class="puzzle-summary'));
        self::assertStringContainsString('About this puzzle', $crawler->filter('.puzzle-summary-heading h2')->text());
    }

    public function testSummaryNeverTalksAboutMembersOnlyInsights(): void
    {
        $browser = self::createClient();

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_4000] as $puzzleId) {
            $crawler = $browser->request('GET', '/en/puzzle/' . $puzzleId);
            $this->assertResponseIsSuccessful();

            $text = $crawler->filter('section.puzzle-summary')->text() . ' ' . $this->metaDescription($crawler);

            foreach (['difficult', 'harder', 'easier', 'percentile', 'faster than', 'tier'] as $insightWord) {
                self::assertStringNotContainsStringIgnoringCase($insightWord, $text);
            }
        }
    }

    public function testSummaryShowsEveryOtherNameAndEveryEan(): void
    {
        $browser = self::createClient();
        // "Also known as": every other name with its language, on an English page in their stored order
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET alternative_names = CAST(:alternativeNames AS jsonb), ean = '4005556175895, 4005555008385' WHERE id = :puzzleId",
            [
                'puzzleId' => PuzzleFixture::PUZZLE_500_01,
                'alternativeNames' => '[{"name": "Bayerische Romanze", "language": "de"}, {"name": "Bavorská romance", "language": "cs"}]',
            ],
        );

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertSame([
            // Each code on its own line
            'EAN' => '4005556175895 4005555008385',
            'Product number' => 'RB-500-001',
            'Also known as' => 'Bayerische Romanze · German Bavorská romance · Czech',
            'Used at' => self::usedAtFact($crawler->filter('section.puzzle-summary')),
        ], self::summaryFacts($crawler->filter('section.puzzle-summary')));
        self::assertCount(3, $crawler->filter('section.puzzle-summary [data-used-at-line="round"]'));

        // One EAN is enough for the meta description - at its end, after the times and the call to action
        self::assertStringStartsWith('Ravensburger Puzzle 1 (500 pieces): fastest solo ', $this->metaDescription($crawler));
        self::assertStringEndsWith('. Compare your time. EAN 4005556175895.', $this->metaDescription($crawler));
    }

    public function testPuzzleWithoutTimesInvitesToLogTheFirstOne(): void
    {
        $browser = self::createClient();

        // PUZZLE_4000: nobody solved it yet
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_4000);

        $this->assertResponseIsSuccessful();
        $summary = $crawler->filter('section.puzzle-summary');
        self::assertSame('Puzzle 16 is a 4000-piece jigsaw puzzle by Ravensburger.', $summary->filter('p.puzzle-summary-intro')->text());
        self::assertSame(['EAN' => '4005556999996'], self::summaryFacts($summary));
        self::assertSame([], self::summaryTimes($summary));
        self::assertStringEndsWith('No solve times yet – log yours and be the first on the leaderboard.', $summary->text());

        $addLink = $summary->filter('a[rel="nofollow"]');
        self::assertCount(1, $addLink);
        self::assertSame('/en/puzzle-add/' . PuzzleFixture::PUZZLE_4000, $addLink->attr('href'));

        self::assertSame(
            'Ravensburger Puzzle 16 (4000 pieces): no solve times yet – log yours and be the first. EAN 4005556999996.',
            $this->metaDescription($crawler),
        );
    }

    public function testPuzzleSolvedOnlyInPairsHasNoSoloTimesYet(): void
    {
        $browser = self::createClient();

        // PUZZLE_1000_03: one pair solve (4000 s), no solo solve
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);

        $this->assertResponseIsSuccessful();
        $summary = $crawler->filter('section.puzzle-summary');
        self::assertSame([
            ['', 'Solves', 'Median', 'Fastest'],
            ['Pairs', '1', '–', '01:06:40'],
        ], self::summaryTimes($summary));
        self::assertStringEndsWith('No solo times yet – log yours and be the first on the solo leaderboard.', $summary->text());
        self::assertSame(
            'Ravensburger Puzzle 8 (1000 pieces): no solo times yet; 1 pair solve in 1h 6min. Compare your time. EAN 4005556789012.',
            $this->metaDescription($crawler),
        );
    }

    public function testPuzzleWithOneSoloSolveDoesNotRepeatTheTimeAsMedian(): void
    {
        $browser = self::createClient();

        // PUZZLE_1500_02: one solo solve (7000 s)
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_02);

        $this->assertResponseIsSuccessful();
        self::assertSame([
            ['', 'Solves', 'Median', 'Fastest'],
            ['Solo', '1', '–', '01:56:40'],
        ], self::summaryTimes($crawler->filter('section.puzzle-summary')));
        self::assertSame(
            'Trefl Puzzle 13 (1500 pieces): fastest solo time 1h 56min so far. Compare your time. EAN 5900511101010.',
            $this->metaDescription($crawler),
        );
    }

    public function testEmbargoedImageKeepsTheCodesOutOfSummaryAndMetaDescription(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET ean = '4005556000017', identification_number = 'EMBARGO-1' WHERE id = :puzzleId",
            ['puzzleId' => PuzzleFixture::PUZZLE_HIDDEN_IMAGE],
        );

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_HIDDEN_IMAGE);

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('4005556000017', (string) $browser->getResponse()->getContent());

        $summary = $crawler->filter('section.puzzle-summary');
        self::assertSame('Puzzle Hidden Image is a 1000-piece jigsaw puzzle by Ravensburger.', $summary->filter('p.puzzle-summary-intro')->text());
        self::assertArrayNotHasKey('EAN', self::summaryFacts($summary));
        self::assertArrayNotHasKey('Product number', self::summaryFacts($summary));
        self::assertStringNotContainsString('EMBARGO-1', $summary->text());
        self::assertStringNotContainsString('EMBARGO-1', $this->metaDescription($crawler));
        self::assertStringNotContainsString('EAN', $this->metaDescription($crawler));
    }

    /**
     * One solo time and one pair solve: both named, the call to action, the EAN last (a UPC with its leading zero)
     */
    #[DataProvider('soloAndPairDescriptions')]
    public function testMetaDescriptionNamesTheSoloTimeAndThePairSolve(string $url, string $description): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET name = 'The World of Trolls', pieces_count = 150, ean = '45570100330' WHERE id = :puzzleId",
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_01],
        );
        $this->setSoloStatistics(PuzzleFixture::PUZZLE_1000_01, count: 1, medianSeconds: 573, fastestSeconds: 573);
        $this->setGroupStatistics(PuzzleFixture::PUZZLE_1000_01, pairCount: 1, pairFastestSeconds: 1313, teamCount: 0, teamFastestSeconds: null);

        $crawler = $browser->request('GET', $url . PuzzleFixture::PUZZLE_1000_01);

        $this->assertResponseIsSuccessful();
        self::assertSame($description, $this->metaDescription($crawler));
    }

    /**
     * @return Generator<string, array{string, string}>
     */
    public static function soloAndPairDescriptions(): Generator
    {
        yield 'en' => [
            '/en/puzzle/',
            'Ravensburger The World of Trolls (150 pieces): fastest solo time 9min 33s so far; 1 pair solve in 21min 53s. Compare your time. EAN 045570100330.',
        ];
        yield 'cs' => [
            '/puzzle/',
            'Ravensburger The World of Trolls (150 dílků): zatím nejrychlejší sólo čas 9min 33s; 1 složení ve dvojici za 21min 53s. Porovnej svůj čas. EAN 045570100330.',
        ];
    }

    public function testMetaDescriptionCountsPairAndTeamSolves(): void
    {
        $browser = self::createClient();

        // PUZZLE_1000_03: no solo time, three pair and two team solves
        $this->setGroupStatistics(PuzzleFixture::PUZZLE_1000_03, pairCount: 3, pairFastestSeconds: 2735, teamCount: 2, teamFastestSeconds: 1500);
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            'Ravensburger Puzzle 8 (1000 pieces): no solo times yet; 3 pair solves, fastest 45min 35s; 2 team solves, fastest 25min. Compare your time. EAN 4005556789012.',
            $this->metaDescription($crawler),
        );

        // Team solves only
        $this->setGroupStatistics(PuzzleFixture::PUZZLE_1000_03, pairCount: 0, pairFastestSeconds: null, teamCount: 1, teamFastestSeconds: 3600);
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            'Ravensburger Puzzle 8 (1000 pieces): no solo times yet; 1 team solve in 1h. Compare your time. EAN 4005556789012.',
            $this->metaDescription($crawler),
        );
    }

    public function testTitleAndMetaDescriptionOfASolvedPuzzle(): void
    {
        $browser = self::createClient();
        $this->setSoloStatistics(PuzzleFixture::PUZZLE_500_01, count: 12, medianSeconds: 3725, fastestSeconds: 1666);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertSame('Ravensburger Puzzle 1 – 500 Piece Puzzle', $crawler->filter('title')->text());

        $description = 'Ravensburger Puzzle 1 (500 pieces): fastest solo 27min 46s, median 1h 2min, 12 solves. Compare your time.';
        self::assertSame($description, $this->metaDescription($crawler));

        // The H1 carries no brand (breadcrumb + brand link already show it), "500&nbsp;pieces" stays
        self::assertSame("Puzzle 1 500\u{a0}pieces", $crawler->filter('h1')->text());

        // PUZZLE_500_01 has marketplace offers: the Product JSON-LD describes it with the meta description
        $product = $crawler->filter('script[type="application/ld+json"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), '"Product"'),
        );
        self::assertCount(1, $product);
        /** @var array{description: string} $productData */
        $productData = json_decode($product->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($description, $productData['description']);
    }

    /**
     * A tag's event is a "Used at" line; a tag without any event is its name alone in the Details - never a
     * ?tag= filter URL
     */
    public function testATagIsItsEventsLineOrItsNameAlone(): void
    {
        $browser = self::createClient();
        self::tagPuzzle(PuzzleFixture::PUZZLE_1000_04, TagFixture::TAG_WJPC, TagFixture::TAG_ONLINE);

        // A guest reads the (approved) WJPC 2024 event in "About this puzzle", so the Details say only the other tag
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $this->assertResponseIsSuccessful();
        self::assertSame('WJPC 2024', self::summaryFacts($crawler->filter('section.puzzle-summary'))['Used at'] ?? null);
        self::assertSame(['Online Competition'], self::usedAtLines($crawler->filter('#puzzleDetails')));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $this->assertResponseIsSuccessful();
        self::assertSame(['WJPC 2024', 'Online Competition'], self::usedAtLines($crawler->filter('#puzzleDetails')));
        self::assertSame(['/en/events/wjpc-2024'], $crawler->filter('#puzzleDetails [data-used-at-line] a')->extract(['href']));
        self::assertCount(0, $crawler->filter('#puzzleDetails .badge'));
        self::assertCount(0, $crawler->filter('#puzzleDetails a[href*="tag="]'));
    }

    /**
     * An event keeps its puzzle secret until the round starts: its tag on the puzzle must not name it before that
     */
    public function testATagDoesNotNameAnEventThatKeepsThePuzzleSecret(): void
    {
        $browser = self::createClient();
        self::tagPuzzle(PuzzleFixture::PUZZLE_1000_04, TagFixture::TAG_WJPC);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, hide_mode) VALUES (:id, :roundId, :puzzleId, true, 'entirely')",
            [
                'id' => Uuid::uuid7()->toString(),
                'roundId' => CompetitionRoundFixture::ROUND_WJPC_FINAL,
                'puzzleId' => PuzzleFixture::PUZZLE_1000_04,
            ],
        );

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $playerId) {
            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

            $this->assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-used-at-line]'));
            self::assertStringNotContainsString('WJPC', $crawler->filter('main')->text());
        }
    }

    /**
     * "Used at" lines for guests (docs/features/events-page/high-frequency-series.md P24): "<series> · <edition> · <day>
     * · <category>" linking the edition page at the round, at most 10 rounds, then "and N more" - and none of it in the
     * header's Details, which a guest reads in "About this puzzle" at the bottom
     */
    public function testGuestSummaryListsTheRoundsAndHowManyMore(): void
    {
        $browser = self::createClient();
        $scenario = new SeriesEditionScenario(self::getContainer());
        $puzzleId = $scenario->puzzle();
        $seriesId = $scenario->series();
        $editionId = $scenario->edition($seriesId, 'Jam No. 154', '2026-10-07');
        $roundId = $scenario->round($editionId, RoundCategory::Duo, '2026-10-07 19:00', puzzleIds: [$puzzleId]);

        for ($jam = 1; $jam <= 11; $jam++) {
            $day = sprintf('2026-08-%02d', $jam);
            $scenario->round($scenario->edition($seriesId, 'Jam No. ' . $jam, $day), RoundCategory::Solo, $day . ' 19:00', puzzleIds: [$puzzleId]);
        }

        $crawler = $browser->request('GET', '/en/puzzle/' . $puzzleId);

        $this->assertResponseIsSuccessful();
        $summary = $crawler->filter('section.puzzle-summary');
        $lines = $summary->filter('[data-used-at-line="round"]');
        self::assertCount(10, $lines);
        self::assertSame('Lantern Weekly Jam · Jam No. 154 · Wed, 7 Oct 2026 · Pair', self::normalizedSpaces($lines->first()->text()));
        $href = (string) $lines->first()->filter('a')->attr('href');
        self::assertStringStartsWith('/en/series/hfs-', $href);
        self::assertStringEndsWith('#round-' . $roundId, $href);
        self::assertSame('and 2 more', $summary->filter('[data-used-at-more]')->text());

        self::assertCount(0, $crawler->filter('[data-puzzle-details-used-at]'));
        self::assertCount(0, $crawler->filter('[data-bs-target="#puzzleDetails"]'), 'Nothing else for the Details of a puzzle without codes or tags');
    }

    /**
     * A signed-in player has no "About this puzzle" - the round lines are in the header's Details, collapsed until
     * opened; the toggle is there for them even when the puzzle has no codes, names or tags
     */
    public function testSignedInPlayerFindsTheRoundsInTheDetails(): void
    {
        $browser = self::createClient();
        $scenario = new SeriesEditionScenario(self::getContainer());
        $puzzleId = $scenario->puzzle();
        $scenario->round($scenario->edition($scenario->series(), 'Jam No. 154', '2026-10-07'), RoundCategory::Team, '2026-10-07 19:00', puzzleIds: [$puzzleId]);
        $unusedPuzzleId = $scenario->puzzle('Quiet Harbor');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . $puzzleId);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('section.puzzle-summary'));
        self::assertCount(1, $crawler->filter('button[data-bs-target="#puzzleDetails"]'));
        $details = $crawler->filter('div.collapse#puzzleDetails');
        self::assertCount(1, $details);
        self::assertStringNotContainsString('show', (string) $details->attr('class'), 'Collapsed until opened');
        self::assertSame(['Lantern Weekly Jam · Jam No. 154 · <day> · Team'], self::usedAtLines($details->filter('[data-puzzle-details-used-at]')));
        // As in the lists: no weekday, the year only when it is another one
        $day = TestClock::now()->format('Y') === '2026' ? '7 Oct' : '7 Oct 2026';
        self::assertStringContainsString(' · ' . $day . ' · Team', self::normalizedSpaces($details->filter('[data-used-at-line]')->text()));

        // PUZZLE_500_01: its three rounds, newest first
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertSame([
            'Czech National Championship 2024 · <day> · Solo',
            'WJPC 2024 · <day> · Solo',
            'Moonlight Sprint League · Season One · <day> · Solo',
        ], self::usedAtLines($crawler->filter('#puzzleDetails')));

        // Used nowhere, nothing else to show: no Details at all
        $crawler = $browser->request('GET', '/en/puzzle/' . $unusedPuzzleId);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('button[data-bs-target="#puzzleDetails"]'));
    }

    /**
     * Every locale has the summary, title and description translated - no raw placeholder, no missing key.
     */
    #[DataProvider('localesAndPuzzles')]
    public function testSummaryTitleAndDescriptionAreTranslated(string $locale, string $puzzleId): void
    {
        $browser = self::createClient();
        $url = self::getContainer()->get(UrlGeneratorInterface::class)->generate('puzzle_detail', [
            'puzzleId' => $puzzleId,
            '_locale' => $locale,
        ]);

        $crawler = $browser->request('GET', $url);

        $this->assertResponseIsSuccessful();

        foreach (
            [
            $crawler->filter('title')->text(),
            $this->metaDescription($crawler),
            $crawler->filter('section.puzzle-summary')->text(),
            ] as $text
        ) {
            self::assertStringNotContainsString('%', $text);
            self::assertStringNotContainsString('puzzle_detail.', $text);
        }
    }

    /**
     * @return Generator<string, array{string, string}>
     */
    public static function localesAndPuzzles(): Generator
    {
        foreach (['cs', 'en', 'es', 'ja', 'fr', 'de'] as $locale) {
            yield $locale . ': times, rounds and product number' => [$locale, PuzzleFixture::PUZZLE_500_01];
            yield $locale . ': solo and pair times' => [$locale, PuzzleFixture::PUZZLE_1000_01];
            yield $locale . ': no times' => [$locale, PuzzleFixture::PUZZLE_4000];
            yield $locale . ': pair time only' => [$locale, PuzzleFixture::PUZZLE_1000_03];
            yield $locale . ': one solo time' => [$locale, PuzzleFixture::PUZZLE_1500_02];
        }
    }

    public function testCzechSummaryHasCzechLabelsAndNumbers(): void
    {
        $browser = self::createClient();
        $this->setSoloStatistics(PuzzleFixture::PUZZLE_300, count: 2496, medianSeconds: 2413, fastestSeconds: 990);

        $crawler = $browser->request('GET', '/puzzle/' . PuzzleFixture::PUZZLE_300);
        $this->assertResponseIsSuccessful();
        self::assertSame([
            ['', 'Složení', 'Medián', 'Nejrychlejší'],
            ['Sólo', '2496', '00:40:13', '00:16:30'],
        ], array_map(
            static fn (array $row): array => array_map(self::normalizedSpaces(...), $row),
            self::summaryTimes($crawler->filter('section.puzzle-summary')),
        ));
        self::assertSame('Ravensburger Puzzle 11 – puzzle 300 dílků', $crawler->filter('title')->text());

        // PUZZLE_1000_01: used at one competition, its round's category in Czech
        $crawler = $browser->request('GET', '/puzzle/' . PuzzleFixture::PUZZLE_1000_01);
        $this->assertResponseIsSuccessful();
        self::assertArrayHasKey('Použito na', self::summaryFacts($crawler->filter('section.puzzle-summary')));
        self::assertSame(['WJPC 2024 · <day> · Sólo'], self::usedAtLines($crawler->filter('section.puzzle-summary')));
    }

    public function testBreadcrumbLeadsThroughTheIndexableBrandPiecesPage(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        // Ravensburger 500 pieces is an indexable combination: 8 visible puzzles, solved
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertJsonLdIsValid($crawler);

        // The visible line is short - the brand precedes the piece count
        self::assertSame([
            ['Jigsaw Puzzle Database', '/en/puzzle'],
            ['Ravensburger', '/en/puzzle/brand/ravensburger'],
            ["500 pieces", '/en/puzzle/brand/ravensburger/500-pieces'],
            ['Puzzle 1', null],
        ], self::visibleBreadcrumb($crawler));

        self::assertSame([
            ['Jigsaw Puzzle Database', 'http://localhost/en/puzzle'],
            ['Ravensburger', 'http://localhost/en/puzzle/brand/ravensburger'],
            ['Ravensburger 500-Piece Puzzles', 'http://localhost/en/puzzle/brand/ravensburger/500-pieces'],
            ['Puzzle 1', null],
        ], self::breadcrumbJsonLd($crawler));

        // The piece count in the header leads to the same page and still looks like the plain text it was
        $piecesLink = $crawler->filter('#main-content a.text-reset[href="/en/puzzle/brand/ravensburger/500-pieces"]');
        self::assertCount(1, $piecesLink);
        self::assertSame("500\u{a0}pieces", $piecesLink->text());
    }

    public function testBreadcrumbFallsBackToThePiecesHubWhenTheCombinationIsNotIndexable(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        // Trefl has two 500-piece puzzles: its brand × pieces page is noindex, so the 500-piece hub of all brands
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_04);

        $this->assertResponseIsSuccessful();
        self::assertSame([
            ['Jigsaw Puzzle Database', '/en/puzzle'],
            ['Trefl', '/en/puzzle/brand/trefl'],
            ['500 piece puzzles', '/en/puzzle/500-pieces'],
            ['Puzzle 4', null],
        ], self::visibleBreadcrumb($crawler));
        self::assertSame(
            ['Jigsaw Puzzle Database', 'Trefl', '500 piece puzzles', 'Puzzle 4'],
            array_column(self::breadcrumbJsonLd($crawler), 0),
        );

        self::assertCount(1, $crawler->filter('#main-content a.text-reset[href="/en/puzzle/500-pieces"]'));
        self::assertCount(0, $crawler->filter('#main-content a[href="/en/puzzle/brand/trefl/500-pieces"]'));
    }

    public function testOddPieceCountHasNoPiecesLevel(): void
    {
        $browser = self::createClient();

        // 4000 pieces has no hub - neither of all brands nor of Ravensburger
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_4000);

        $this->assertResponseIsSuccessful();
        self::assertSame([
            ['Jigsaw Puzzle Database', '/en/puzzle'],
            ['Ravensburger', '/en/puzzle/brand/ravensburger'],
            ['Puzzle 16', null],
        ], self::visibleBreadcrumb($crawler));
        self::assertCount(3, self::breadcrumbJsonLd($crawler));

        // The piece count stays plain text
        self::assertSame("Puzzle 16 4000\u{a0}pieces", $crawler->filter('h1')->text());
        self::assertCount(0, $crawler->filter('h1 a'));
    }

    public function testBrandWithoutSlugHasNoBrandLevel(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE manufacturer SET slug = NULL WHERE id = :brandId',
            ['brandId' => ManufacturerFixture::MANUFACTURER_TREFL],
        );

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02);

        $this->assertResponseIsSuccessful();
        self::assertSame([
            ['Jigsaw Puzzle Database', '/en/puzzle'],
            ['1000 piece puzzles', '/en/puzzle/1000-pieces'],
            ['Puzzle 7', null],
        ], self::visibleBreadcrumb($crawler));

        // Without its own level the brand stays in the puzzle's name
        self::assertSame(
            ['Jigsaw Puzzle Database', '1000 piece puzzles', 'Trefl Puzzle 7'],
            array_column(self::breadcrumbJsonLd($crawler), 0),
        );
        self::assertCount(0, $crawler->filter('#main-content a[href^="/en/puzzle/brand/"]'));
    }

    public function testEmbargoedPuzzleKeepsItsProductNumberOutOfThePage(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE puzzle SET ean = '4005556000017', identification_number = 'EMBARGO-1' WHERE id = :puzzleId",
            ['puzzleId' => PuzzleFixture::PUZZLE_HIDDEN_IMAGE],
        );
        // A marketplace offer brings in the Product structured data
        $database->executeStatement(
            "INSERT INTO sell_swap_list_item (id, listing_type, price, condition, added_at, published_on_marketplace, reserved, player_id, puzzle_id)
             VALUES (:id, 'sell', 10, 'normal', " . TestClock::SQL_NOW . ", true, false, :playerId, :puzzleId)",
            ['id' => Uuid::uuid7()->toString(), 'playerId' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzleId' => PuzzleFixture::PUZZLE_HIDDEN_IMAGE],
        );

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_HIDDEN_IMAGE);

        $this->assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('EMBARGO-1', $html);
        self::assertStringNotContainsString('4005556000017', $html);

        $product = self::productJsonLd($crawler);
        self::assertArrayNotHasKey('sku', $product);
        self::assertArrayNotHasKey('mpn', $product);
        self::assertArrayNotHasKey('gtin13', $product);

        // A puzzle without an embargo shows its product number
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertStringContainsString('RB-500-001', $crawler->filter('#main-content #puzzleDetails')->text());
        self::assertSame('RB-500-001', self::productJsonLd($crawler)['sku']);
    }

    public function testPhotoLinkAndSharedImagesUseTheLargeStrippedPresetNeverTheOriginal(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET image = :image WHERE id = :puzzleId',
            ['image' => 'box-with-exif.jpg', 'puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );

        // PUZZLE_500_01 has a marketplace offer, so the page carries Product structured data as well
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        // Link previews, structured data and the "open photo" link get the 1200 px preset with the metadata
        // stripped - the uploaded original can still carry EXIF, including the GPS position
        $largeImage = self::getContainer()->get(ImageThumbnailTwigExtension::class)->thumbnailUrl('box-with-exif.jpg', 'puzzle_large');
        self::assertSame($largeImage, $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame($largeImage, $crawler->filter('meta[name="twitter:image"]')->attr('content'));
        self::assertSame($largeImage, self::productJsonLd($crawler)['image']);
        self::assertSame($largeImage, self::primaryImageOfPage($crawler));
        self::assertSame($largeImage, $crawler->filter('.puzzle-head-image a.gallery-item')->attr('href'));
        self::assertStringNotContainsString('/original/box-with-exif.jpg', (string) $browser->getResponse()->getContent());
    }

    /**
     * Google showed another puzzle's box (from the related puzzles strip) next to a puzzle page. The page names its
     * own picture as primaryImageOfPage - also without offers, when there is no Product block - and no other puzzle's
     * picture is an <img> Google could pick: the related boxes are CSS backgrounds, which Google does not index.
     */
    public function testThePuzzlesOwnPictureIsTheOnlyPreviewCandidate(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());
        // Every Trefl puzzle gets a picture, so the related puzzles of PUZZLE_1000_04 have one too
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET image = 'box-' || id || '.jpg'
             WHERE manufacturer_id = (SELECT manufacturer_id FROM puzzle WHERE id = :puzzleId)",
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_04],
        );
        $ownImage = 'box-' . PuzzleFixture::PUZZLE_1000_04 . '.jpg';

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $this->assertResponseIsSuccessful();
        $largeImage = self::getContainer()->get(ImageThumbnailTwigExtension::class)->thumbnailUrl($ownImage, 'puzzle_large');
        self::assertSame($largeImage, $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame($largeImage, self::primaryImageOfPage($crawler));
        // No offers, no Product block - ItemPage is the only structured data naming the picture
        self::assertCount(0, $crawler->filter('script[type="application/ld+json"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), '"Product"'),
        ));

        // Every <img> from the image host shows this puzzle (or a player's avatar in the rankings)
        $imageFiles = [];
        foreach ($crawler->filter('img')->each(static fn (Crawler $image): string => $image->attr('src') . ' ' . $image->attr('srcset')) as $urls) {
            preg_match_all('~/plain/(\S+)~', $urls, $matches);
            $imageFiles = [...$imageFiles, ...$matches[1]];
        }
        self::assertContains($ownImage, $imageFiles);
        foreach ($imageFiles as $imageFile) {
            if (!str_starts_with($imageFile, 'avatars/')) {
                self::assertSame($ownImage, $imageFile);
            }
        }

        // The related puzzles' boxes are still shown, as backgrounds
        $related = $crawler->filter('.puzzle-related');
        self::assertCount(3, $related->filter('a.puzzle-related-card'));
        self::assertCount(0, $related->filter('img'));
        $relatedId = basename((string) $related->filter('a.puzzle-related-card')->first()->attr('href'));
        $style = self::decodedCssEscapes((string) $related->filter('.puzzle-related-picture')->first()->attr('style'));
        $thumbnails = self::getContainer()->get(ImageThumbnailTwigExtension::class);
        self::assertStringContainsString("url('" . $thumbnails->thumbnailUrl('box-' . $relatedId . '.jpg', 'puzzle_small') . "') 1x", $style);
        self::assertStringContainsString("url('" . $thumbnails->thumbnailUrl('box-' . $relatedId . '.jpg', 'puzzle_medium') . "') 2x", $style);
    }

    public function testOffersBadgeShowsTheLowestPrice(): void
    {
        $browser = self::createClient();

        // PUZZLE_500_01: one offer on the marketplace, £25 (the other one of the fixtures is not published)
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertSame('1 offer from £25', $crawler->filter('a.puzzle-offers-badge')->text());

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE sell_swap_list_item SET price = 12.5 WHERE id = :id',
            ['id' => SellSwapListItemFixture::SELLSWAP_01],
        );

        // Pence stay, and it is the price of the Product structured data
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertSame('1 offer from £12.50', $crawler->filter('a.puzzle-offers-badge')->text());
        /** @var list<array{price: float, priceCurrency: string}> $offers */
        $offers = self::productJsonLd($crawler)['offers'];
        self::assertSame([12.5, 'GBP'], [$offers[0]['price'], $offers[0]['priceCurrency']]);

        // Every language formats money its own way
        $crawler = $browser->request('GET', '/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertSame('1 nabídka od 12,50 £', self::normalizedSpaces($crawler->filter('a.puzzle-offers-badge')->text()));
    }

    /**
     * Turbo streams (wishlist, collection, for sale, lending) replace the whole content of .puzzle-pills-… and the switches: what else stands
     * in it is gone after the first change
     */
    public function testOnlyTheMarksStandWhereTheStreamsPutThem(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.puzzle-head-facts > a.puzzle-offers-badge'));
        $marks = $crawler->filter('.puzzle-pills-' . PuzzleFixture::PUZZLE_500_01);
        self::assertCount(1, $marks);
        self::assertCount(1, $crawler->filter('.puzzle-toggles-' . PuzzleFixture::PUZZLE_500_01));
        self::assertGreaterThan(0, $crawler->filter('.puzzle-status-toggle.is-on')->count(), 'control: the member has this puzzle');
        // The lists' marks would say it all twice
        self::assertCount(0, $crawler->filter('#puzzle-badges-' . PuzzleFixture::PUZZLE_500_01));
        self::assertCount(0, $marks->filter('.puzzle-offers-badge, a[href*="pending-proposals"]'));
    }

    public function testOffersBadgeWithoutAPriceSaysHowMany(): void
    {
        $browser = self::createClient();

        // PUZZLE_500_02: one swap offer, no price
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);

        $this->assertResponseIsSuccessful();
        self::assertSame('1 offer', $crawler->filter('a.puzzle-offers-badge')->text());

        // One, a few, many - in the words of every language, as with a price
        $translator = self::getContainer()->get(TranslatorInterface::class);

        foreach (
            [
                'en' => ['1 offer', '3 offers', '5 offers'],
                'cs' => ['1 nabídka', '3 nabídky', '5 nabídek'],
                'de' => ['1 Angebot', '3 Angebote', '5 Angebote'],
                'es' => ['1 oferta', '3 ofertas', '5 ofertas'],
                'fr' => ['1 offre', '3 offres', '5 offres'],
                'ja' => ['1件のオファー', '3件のオファー', '5件のオファー'],
            ] as $locale => $expected
        ) {
            self::assertSame($expected, array_map(
                static fn (int $count): string => $translator->trans('puzzler_offers.badge', ['%count%' => $count], locale: $locale),
                [1, 3, 5],
            ), $locale);
        }
    }

    public function testRelatedPuzzlesShareTheBrandAndPieceCount(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        $related = $crawler->filter('.puzzle-related');
        self::assertSame('More Ravensburger 500-piece puzzles', $related->filter('h2')->text());

        // Puzzle 2, Puzzle 3 and Intel Test Puzzle A are the most solved, Intel Test Puzzle B the only other solved one
        self::assertSame(
            [
                '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02,
                '/en/puzzle/' . PuzzleFixture::PUZZLE_500_03,
                '/en/puzzle/018d0008-0000-0000-0000-000000000001',
                '/en/puzzle/018d0008-0000-0000-0000-000000000002',
            ],
            $related->filter('a.puzzle-related-card')->extract(['href']),
        );
        // The heading names the piece count, the cards do not repeat it
        self::assertStringNotContainsString('pieces', $related->filter('.puzzle-related-list')->text());

        $allLink = $related->filter('p a');
        self::assertSame('All Ravensburger 500-piece puzzles', $allLink->text());
        self::assertSame('/en/puzzle/brand/ravensburger/500-pieces', $allLink->attr('href'));
    }

    /**
     * The related puzzles and "About this puzzle" serve search engines and guests - a signed-in player has those facts
     * higher up, and the related puzzles' query does not run for them.
     */
    public function testSignedInPlayerSeesNeitherRelatedPuzzlesNorTheSummary(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-related'));
        self::assertCount(0, $crawler->filter('section.puzzle-summary'));
        self::assertCount(0, $crawler->filter('.puzzle-summary-heading h2'));
    }

    public function testRelatedPuzzlesFallBackToTheWholeBrand(): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());

        // Trefl has one other 1000-piece puzzle - too few for the module
        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $this->assertResponseIsSuccessful();
        $related = $crawler->filter('.puzzle-related');
        self::assertSame('More Trefl puzzles', $related->filter('h2')->text());
        self::assertSame(
            ["1000\u{a0}pieces", "500\u{a0}pieces", "1500\u{a0}pieces"],
            $related->filter('a.puzzle-related-card small')->each(static fn (Crawler $pieces): string => $pieces->text()),
        );

        $allLink = $related->filter('p a');
        self::assertSame('Show all Trefl puzzles', $allLink->text());
        self::assertSame('/en/puzzle/brand/trefl', $allLink->attr('href'));
    }

    /**
     * The breadcrumb, the related puzzles and the offers badge are translated in every locale.
     */
    #[DataProvider('locales')]
    public function testBreadcrumbRelatedPuzzlesAndOffersAreTranslated(string $locale): void
    {
        $browser = self::createClient();
        self::clearCatalogueStatsCache($browser->getContainer());
        $urlGenerator = self::getContainer()->get(UrlGeneratorInterface::class);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_04] as $puzzleId) {
            $crawler = $browser->request('GET', $urlGenerator->generate('puzzle_detail', ['puzzleId' => $puzzleId, '_locale' => $locale]));
            $this->assertResponseIsSuccessful();

            $texts = [
                $crawler->filter('nav.puzzle-breadcrumb')->text(),
                $crawler->filter('.puzzle-related h2')->text(),
                $crawler->filter('.puzzle-related p a')->text(),
                ...$crawler->filter('a.puzzle-offers-badge')->each(static fn (Crawler $badge): string => $badge->text()),
            ];

            foreach ($texts as $text) {
                self::assertStringNotContainsString('%', $text);
                self::assertDoesNotMatchRegularExpression('/(puzzle_detail|puzzler_offers|brand_pieces_hub|brand_hub)\./', $text);
            }
        }
    }

    /**
     * @return Generator<string, array{string}>
     */
    public static function locales(): Generator
    {
        foreach (['cs', 'en', 'es', 'ja', 'fr', 'de'] as $locale) {
            yield $locale => [$locale];
        }
    }

    /**
     * @return list<array{string, null|string}> Label and link of every level of the visible breadcrumb
     */
    private static function visibleBreadcrumb(Crawler $crawler): array
    {
        return $crawler->filter('nav.puzzle-breadcrumb li')->each(static function (Crawler $level): array {
            $link = $level->filter('a');

            return [$level->text(), $link->count() > 0 ? $link->attr('href') : null];
        });
    }

    /**
     * @return list<array{string, null|string}> Name and URL of every level of the BreadcrumbList JSON-LD
     */
    private static function breadcrumbJsonLd(Crawler $crawler): array
    {
        foreach ($crawler->filter('script[type="application/ld+json"]') as $script) {
            $data = json_decode((string) $script->textContent, true, flags: JSON_THROW_ON_ERROR);

            if (!is_array($data) || ($data['@type'] ?? null) !== 'BreadcrumbList') {
                continue;
            }

            /** @var list<array{position: int, name: string, item?: string}> $items */
            $items = $data['itemListElement'];
            self::assertSame(range(1, count($items)), array_column($items, 'position'));

            return array_map(static fn (array $item): array => [$item['name'], $item['item'] ?? null], $items);
        }

        self::fail('The page has no BreadcrumbList JSON-LD');
    }

    /**
     * @return array<string, mixed>
     */
    private static function productJsonLd(Crawler $crawler): array
    {
        $product = $crawler->filter('script[type="application/ld+json"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), '"Product"'),
        );
        self::assertCount(1, $product);

        /** @var array<string, mixed> $data */
        $data = json_decode($product->text(), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    private static function primaryImageOfPage(Crawler $crawler): string
    {
        $page = $crawler->filter('script[type="application/ld+json"]')->reduce(
            static fn (Crawler $script): bool => str_contains($script->text(), '"ItemPage"'),
        );
        self::assertCount(1, $page);

        /** @var array{primaryImageOfPage: array{url: string, contentUrl: string}} $data */
        $data = json_decode($page->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($data['primaryImageOfPage']['url'], $data['primaryImageOfPage']['contentUrl']);

        return $data['primaryImageOfPage']['url'];
    }

    /**
     * Twig's css escaper writes every character but letters and digits as "\HEX "
     */
    private static function decodedCssEscapes(string $css): string
    {
        return (string) preg_replace_callback(
            '~\\\\([0-9A-Fa-f]{1,6}) ?~',
            static fn (array $escape): string => mb_chr((int) hexdec($escape[1])),
            $css,
        );
    }

    private static function normalizedSpaces(string $text): string
    {
        return str_replace(["\u{a0}", "\u{202f}"], ' ', $text);
    }

    /**
     * @return array<string, string> label => value of the summary's facts list
     */
    private static function summaryFacts(Crawler $summary): array
    {
        return array_combine(
            $summary->filter('dl.puzzle-summary-facts dt')->each(static fn (Crawler $label): string => $label->text()),
            $summary->filter('dl.puzzle-summary-facts dd')->each(static fn (Crawler $value): string => $value->text()),
        );
    }

    /**
     * The "Used at" lines of a summary or of the Details, each round's day (which moves with the clock) as "<day>"
     *
     * @return list<string>
     */
    private static function usedAtLines(Crawler $within): array
    {
        return $within->filter('[data-used-at-line]')->each(
            static fn (Crawler $line): string => (string) preg_replace('/ · (?:[^·]+ \d{4}|\d{1,2} \p{L}+)(?= · )/u', ' · <day>', self::normalizedSpaces(trim($line->text()))),
        );
    }

    /**
     * The text of the summary's "Used at" value as summaryFacts() reads it
     */
    private static function usedAtFact(Crawler $summary): string
    {
        return $summary->filter('[data-puzzle-used-at]')->text();
    }

    /**
     * @return list<list<string>> the summary's table of solves, header row first
     */
    private static function summaryTimes(Crawler $summary): array
    {
        return $summary->filter('table.puzzle-summary-times tr')->each(
            static fn (Crawler $row): array => $row->filter('th, td')->each(static fn (Crawler $cell): string => $cell->text()),
        );
    }

    private static function tagPuzzle(string $puzzleId, string ...$tagIds): void
    {
        foreach ($tagIds as $tagId) {
            self::getContainer()->get(Connection::class)->executeStatement(
                'INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tagId, :puzzleId)',
                ['tagId' => $tagId, 'puzzleId' => $puzzleId],
            );
        }
    }

    private function setSoloStatistics(string $puzzleId, int $count, int $medianSeconds, int $fastestSeconds): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_statistics SET solved_times_solo_count = :count, median_time_solo = :median, fastest_time_solo = :fastest WHERE puzzle_id = :puzzleId',
            ['count' => $count, 'median' => $medianSeconds, 'fastest' => $fastestSeconds, 'puzzleId' => $puzzleId],
        );
    }

    private function setGroupStatistics(string $puzzleId, int $pairCount, null|int $pairFastestSeconds, int $teamCount, null|int $teamFastestSeconds): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_statistics
             SET solved_times_duo_count = :pairCount, fastest_time_duo = :pairFastest, median_time_duo = :pairFastest,
                 solved_times_team_count = :teamCount, fastest_time_team = :teamFastest, median_time_team = :teamFastest
             WHERE puzzle_id = :puzzleId',
            [
                'pairCount' => $pairCount,
                'pairFastest' => $pairFastestSeconds,
                'teamCount' => $teamCount,
                'teamFastest' => $teamFastestSeconds,
                'puzzleId' => $puzzleId,
            ],
        );
    }

    private function metaDescription(Crawler $crawler): string
    {
        return (string) $crawler->filter('meta[name="description"]')->attr('content');
    }
}
