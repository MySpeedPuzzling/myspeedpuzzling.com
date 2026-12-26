<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\RelaxSolveSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Who solved a puzzle in relax mode (docs/features/relax-solves.md "Puzzle page, who solved it relaxed"): a link above
 * the leaderboard down to "Solved in relax mode" after it - one row per player or pair/team, newest first, undated
 * last, the page's filters applied; a tab with relax solves only stays clickable and says so instead of "be the first".
 *
 * PUZZLE_1000_02 has solo times of PLAYER_REGULAR (2), PLAYER_PRIVATE and PLAYER_WITH_STRIPE, no pair/team time, and the
 * undated relax solve TIME_46 of PLAYER_REGULAR.
 */
final class PuzzleTimesRelaxTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use RelaxSolveSeeding;
    use UnfinishedResultSeeding;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;
    private const string ADMIN_NAME = 'Admin User';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testRelaxSolversAreListedAfterTheLeaderboardNewestFirst(): void
    {
        $withPhoto = $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, daysAgo: 2, photo: 'finish.jpg');
        $this->seedRelaxSolve(PlayerFixture::PLAYER_WITH_FAVORITES, self::PUZZLE, daysAgo: 5);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_WITH_FAVORITES, self::PUZZLE, daysAgo: 9);

        $html = $this->render('solo');

        // The link counts the solves, the list has a row per player - PLAYER_REGULAR too, who also has a time (Jan 2026-12-06).
        // Short on screen so Filters fit next to it on a phone, the whole sentence its label; it jumps, no glide
        self::assertSame(1, substr_count($html, 'data-testid="relax-link"'));
        self::assertStringContainsString('aria-label="4x solved in relax mode"', $html);
        self::assertStringContainsString('4× relax mode</span>', $html);
        self::assertStringContainsString('data-action="jump-link#jump"', $html);
        self::assertStringContainsString('href="#relax-solves"', $html);
        self::assertStringContainsString('Solved in relax mode (4×)', $html);
        self::assertSame(3, substr_count($html, 'data-testid="relax-row"'));

        // After every ranked row
        $section = strpos($html, 'id="relax-solves"');
        self::assertIsInt($section);
        self::assertLessThan($section, strrpos($html, 'id="leaderboard-row-'));

        // Newest first, the undated solve last; 2× for two solves
        $list = substr($html, $section);
        $admin = strpos($list, self::ADMIN_NAME);
        $michael = strpos($list, PlayerFixture::PLAYER_WITH_FAVORITES_NAME);
        $john = strpos($list, PlayerFixture::PLAYER_REGULAR_NAME);
        self::assertIsInt($admin);
        self::assertIsInt($michael);
        self::assertIsInt($john);
        self::assertLessThan($michael, $admin);
        self::assertLessThan($john, $michael);
        self::assertStringContainsString('2×', $list);
        self::assertStringContainsString('No date', $list);
        // The camera as on a ranked row (docs/features/result-photos.md "As built: phase 3"): the photo is private, so a
        // visitor gets none
        self::assertStringNotContainsString('data-testid="result-photos-count"', $list);

        // The tab still counts the leaderboard only. A pair's result brings the switch: a guest has none for Solo alone
        self::assertStringNotContainsString('puzzle-category-types', $html);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, puzzlers: [PlayerFixture::PLAYER_ADMIN, 'Grandma']);
        self::assertStringContainsString('Solo 2', new Crawler($this->render('solo'))->filter('.puzzle-category-types')->text());

        // Shown to others: the camera with the count of the result the row opens
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')',
            ['id' => $withPhoto->id->toString()],
        );
        $shown = $this->render('solo');
        $list = substr($shown, (int) strpos($shown, 'id="relax-solves"'));
        self::assertSame(1, substr_count($list, 'data-testid="result-photos-count"'));
        self::assertStringContainsString('1 photo</span>', $list);
    }

    public function testFiltersNarrowTheRelaxList(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, daysAgo: 2);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_WITH_FAVORITES, self::PUZZLE, daysAgo: 5, firstAttempt: true);

        // PLAYER_WITH_FAVORITES lives in Germany, PLAYER_ADMIN and PLAYER_REGULAR in the Czech Republic
        $germany = $this->render('solo', ['country' => 'de']);
        self::assertSame(1, substr_count($germany, 'data-testid="relax-row"'));
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, substr($germany, (int) strpos($germany, 'id="relax-solves"')));

        $firstTries = $this->render('solo', ['onlyFirstTries' => true]);
        self::assertSame(1, substr_count($firstTries, 'data-testid="relax-row"'));
    }

    public function testSuspiciousUnfinishedAndPrivateSolvesAreNotListed(): void
    {
        $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, daysAgo: 2, suspicious: true);
        $this->seedUnfinishedResult(PlayerFixture::PLAYER_WITH_FAVORITES, self::PUZZLE, 812);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_PRIVATE, self::PUZZLE, daysAgo: 1);

        $html = $this->render('solo');

        // Only TIME_46 of PLAYER_REGULAR
        self::assertSame(1, substr_count($html, 'data-testid="relax-row"'));
        self::assertStringContainsString('1x solved in relax mode', $html);

        // The private player sees her own row
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertSame(2, substr_count($this->render('solo'), 'data-testid="relax-row"'));
    }

    public function testATabWithRelaxSolvesOnlyIsClickableAndSaysSo(): void
    {
        $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, puzzlers: [
            PlayerFixture::PLAYER_ADMIN,
            PlayerFixture::PLAYER_WITH_STRIPE,
        ]);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, self::PUZZLE, puzzlers: [
            PlayerFixture::PLAYER_REGULAR,
            'Rita Guest',
        ], daysAgo: 1);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $html = $this->render('duo');

        self::assertStringNotContainsString('disabled', $this->duoTabClasses($html), 'The Pair tab stays clickable.');
        self::assertStringContainsString('Pair 0', new Crawler($html)->filter('.puzzle-category-types')->text());
        self::assertSame(1, substr_count($html, 'data-testid="no-times-relax"'));
        self::assertStringContainsString('No times yet', $html);
        self::assertStringNotContainsString('data-testid="be-first-to-solve"', $html);
        self::assertStringNotContainsString('data-testid="relax-link"', $html, 'The list follows right away - no link down to it.');
        self::assertSame(2, substr_count($html, 'data-testid="relax-row"'));
        self::assertStringContainsString('Rita Guest', $html);
        // The viewer's own pair is highlighted, and newest first
        self::assertMatchesRegularExpression('/class="lb-row [^"]*is-own times-row-relax"/', $html);
        self::assertLessThan(strpos($html, self::ADMIN_NAME), strpos($html, 'Rita Guest'));
    }

    /**
     * The tab is clickable for what the viewer sees: a pair with a player they blocked is no relax row of theirs
     */
    public function testATabWhoseRelaxSolvesAreAllHiddenStaysDisabled(): void
    {
        $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, puzzlers: [
            PlayerFixture::PLAYER_ADMIN,
            PlayerFixture::PLAYER_WITH_STRIPE,
        ]);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        self::assertStringNotContainsString('disabled', $this->duoTabClasses($this->render('solo')), 'A guest sees the pair.');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringNotContainsString('puzzle-category-types', $this->render('solo'), 'The blocker has nothing to see but Solo: no switch.');
    }

    public function testATabWithUnfinishedResultsOnlyDoesNotAskToBeTheFirst(): void
    {
        $this->seedUnfinishedResult(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, 555, puzzlers: [
            PlayerFixture::PLAYER_ADMIN,
            PlayerFixture::PLAYER_WITH_STRIPE,
        ]);

        $html = $this->render('duo');

        self::assertSame(1, substr_count($html, 'data-testid="unfinished-row"'));
        self::assertStringNotContainsString('data-testid="be-first-to-solve"', $html);
        self::assertStringNotContainsString('No one has solved', $html);
    }

    public function testATabWithoutAnyResultStillAsksToBeTheFirst(): void
    {
        $html = $this->render('group');

        self::assertSame(1, substr_count($html, 'data-testid="be-first-to-solve"'));
        self::assertStringNotContainsString('data-testid="relax-section"', $html);
    }

    public function testMoreThanTenRowsFoldTheRest(): void
    {
        $players = [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE];

        // 12 pairs of a player and a guest each - 12 rows
        for ($i = 0; $i < 12; $i++) {
            $this->seedRelaxSolve($players[$i % 3], self::PUZZLE, puzzlers: [$players[$i % 3], 'Guest ' . $i], daysAgo: $i + 1);
        }

        $html = $this->render('duo');

        self::assertSame(12, substr_count($html, 'data-testid="relax-row"'));
        self::assertStringContainsString('data-show-rest-target="rows"', $html);
        self::assertStringContainsString('Show 2 more', $html);
    }

    /**
     * Every row opens the result detail - also for a player without any time on the puzzle, solo and a pair with a guest,
     * as a full page and in the modal
     */
    public function testTheResultDetailOfARelaxRowOpens(): void
    {
        $solo = $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE);
        $pair = $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, puzzlers: [PlayerFixture::PLAYER_ADMIN, 'Rita Guest']);

        foreach ([$solo, $pair] as $time) {
            foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $headers) {
                $this->browser->request('GET', '/en/result/' . $time->id->toString(), server: $headers);

                self::assertResponseIsSuccessful();
                $content = (string) $this->browser->getResponse()->getContent();
                self::assertStringContainsString(self::ADMIN_NAME, $content);
                self::assertStringContainsString('Relax', $content);
            }
        }
    }

    private function duoTabClasses(string $html): string
    {
        $tab = new Crawler($html)->filter('.puzzle-category-types button[data-action="live#action"][data-live-action-param="changeResultsCategory"][data-live-category-param="duo"]');
        self::assertCount(1, $tab);

        return (string) $tab->attr('class');
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $category, array $props = []): string
    {
        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => self::PUZZLE,
            'piecesCount' => 1000,
            'category' => $category,
            ...$props,
        ], $this->browser);
        $component->setRouteLocale('en');

        return $component->render()->toString();
    }
}
