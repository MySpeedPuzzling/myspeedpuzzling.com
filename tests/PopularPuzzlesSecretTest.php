<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularPuzzlesView;
use SpeedPuzzling\Web\Results\PopularStripPuzzle;
use SpeedPuzzling\Web\Results\PopularStripsPayload;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Jan's hard rule for the "popular now" view (docs/features/puzzle-overview/popular-puzzles.md "Secret puzzles"):
 * secret, hidden-until and unreleased puzzles NEVER appear - not in the ranking, a chip, Trending or the events strip.
 *
 * One puzzle per case, each qualifying for every surface while visible: 12 players' counted results this week
 * (Trending, nobody before), all through a public event (its chip and the events strip), approved 3 days ago (New) -
 * more players than the 14 visible fillers, so it would rank first. Proved
 * both ways like DraftCanaryTest: made visible, it is on every surface (else the test proves nothing); secret, it is on
 * none - by id and by name, over the whole serialized answer. And the late case: the entries built while it was
 * visible, then it turns secret - the next read (no refresh) leaves it out.
 *
 * Read through the provider and through what a visitor gets: the rendered /en/puzzle in every window (anonymous and
 * signed in) and every "Show more" answer of the week, the month and All time (docs/features/puzzle-overview/popular-puzzles.md
 * "Secret puzzles"). All time on the starting view follows the rule too: the qualifying puzzles are also the most solved
 * of all time (puzzle_statistics), so All time's first page would list them. The compute-time guard alone is proved on
 * the payloads as written to the cache; the tags a row names ("Used at N competitions") are re-checked on every read.
 */
final class PopularPuzzlesSecretTest extends WebTestCase
{
    use PopularPuzzlesSeeding;

    private const string SECRET_NAME = 'Midnight Lantern Embargo';
    private const string CONTROL_NAME = 'Quiet Harbour Morning';

    private KernelBrowser $client;
    private PopularPuzzles $popular;
    private Connection $database;
    private string $eventId;

    /** @var list<string> */
    private array $players;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->popular = self::getContainer()->get(PopularPuzzles::class);
        $this->database = self::getContainer()->get(Connection::class);

        self::quietFixtures();
        self::clearPopularCache();

        $this->players = self::seedPopularPlayers(12);
        $this->eventId = self::seedPopularEvent('Aurora Puzzle Open');

        // Visible fillers: the week has its 10 rows and the rendered Trending its 4 cards after them, without the secret
        // puzzle
        for ($i = 1; $i <= 14; $i++) {
            $this->seedQualifyingPuzzle(sprintf('Filler Meadow %02d', $i), array_slice($this->players, 0, 10));
        }
    }

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideSecretCases(): iterable
    {
        yield 'hide_until ahead' => ['hide_until'];
        yield 'hide_image_until ahead' => ['hide_image_until'];
        yield 'unapproved' => ['unapproved'];
        yield 'a round row still hiding it (not everywhere)' => ['round'];
        yield 'a round row hiding it as a picture only' => ['round_picture'];
        yield 'an unboxed round before its results are published' => ['unboxed'];
    }

    #[DataProvider('provideSecretCases')]
    public function testASecretPuzzleIsOnNoSurfaceAndAVisibleOneIsOnAll(string $case): void
    {
        $control = $this->seedQualifyingPuzzle(self::CONTROL_NAME, $this->players);
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        $this->makeSecret($case, $secret);

        $this->assertAbsentEverywhere($secret, self::SECRET_NAME);
        $this->assertPresentEverywhere($control);

        // The canary: made visible, it is on every surface
        $this->makeVisible($case, $secret);
        self::clearPopularCache();
        $this->assertPresentEverywhere($secret);
        $this->assertPresentEverywhere($control);
    }

    /**
     * Built while visible, then made secret: the very next read leaves it out - the read-time guard, no refresh
     */
    #[DataProvider('provideSecretCases')]
    public function testAPuzzleTurnedSecretAfterTheCacheWasBuiltIsGoneOnTheNextRead(string $case): void
    {
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        $this->makeVisible($case, $secret);

        $this->popular->refresh();
        $this->assertPresentEverywhere($secret);

        $this->makeSecret($case, $secret);

        $this->assertAbsentEverywhere($secret, self::SECRET_NAME);
    }

    /**
     * The compute-time guard alone (the read-time guard masks it everywhere else): the payloads as the refresh writes
     * them to the cache hold no secret puzzle - every window, the strips, All time's first page
     */
    #[DataProvider('provideSecretCases')]
    public function testThePayloadsAsComputedHoldNoSecretPuzzle(string $case): void
    {
        $control = $this->seedQualifyingPuzzle(self::CONTROL_NAME, $this->players);
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        $this->makeSecret($case, $secret);

        $this->popular->refresh();

        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('popular_puzzles_cache');
        $payloads = '';

        foreach ([PopularPuzzles::KEY_WEEK, PopularPuzzles::KEY_MONTH, PopularPuzzles::KEY_STRIPS, PopularPuzzles::KEY_ALL_TIME] as $key) {
            $item = $pool->getItem($key);
            self::assertTrue($item->isHit(), "The refresh wrote {$key}.");
            $payloads .= serialize($item->get());
        }

        self::assertStringNotContainsString($secret, $payloads, "A secret puzzle ({$case}) is in a computed payload by id.");
        self::assertStringNotContainsString(self::SECRET_NAME, $payloads, "A secret puzzle ({$case}) is in a computed payload by name.");
        self::assertStringContainsString($control, $payloads, 'The visible one is computed - the test proves something.');
    }

    /**
     * The movement's previous week is ranked under today's rule too: a puzzle secret now that led the week before counts
     * there for nobody - the row behind it keeps its place ("same", not "up 1") and the payload names it nowhere. Made
     * visible, the row behind it moved up - the test proves something.
     */
    #[DataProvider('provideSecretCases')]
    public function testAPuzzleSecretNowIsNotInThePreviousWeeksRankingEither(string $case): void
    {
        $more = self::seedPopularPlayers(13);

        // The week before: the secret puzzle 13 players, the control 11; this week the control 11 (above the 10-player
        // fillers), the secret puzzle nobody
        $secret = self::seedPopularPuzzle(self::SECRET_NAME);
        self::seedPopularResults($secret, $more, trackedAgo: '-10 days', finishedAgo: '-10 days');
        $control = self::seedPopularPuzzle(self::CONTROL_NAME);
        self::seedPopularResults($control, array_slice($more, 0, 11), trackedAgo: '-10 days', finishedAgo: '-10 days');
        self::seedPopularResults($control, array_slice($more, 0, 11));
        $this->makeSecret($case, $secret);

        $this->popular->refresh();

        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('popular_puzzles_cache');
        $payload = serialize($pool->getItem(PopularPuzzles::KEY_WEEK)->get());
        self::assertStringNotContainsString($secret, $payload, "A secret puzzle ({$case}) is in the week's payload by id.");

        $move = $this->entryOfList($this->popular->list(PopularWindow::Week)->entries, $control)?->move;
        self::assertNotNull($move);
        self::assertFalse($move->isNew);
        self::assertSame(0, $move->placesGained, "The secret puzzle ({$case}) ranked in the previous week.");

        // The canary: visible, it led the week before - the control moved up one place
        $this->makeVisible($case, $secret);
        self::clearPopularCache();
        $this->popular->refresh();
        self::assertSame(1, $this->entryOfList($this->popular->list(PopularWindow::Week)->entries, $control)?->move?->placesGained);
    }

    /**
     * A quiet week and month (sandbox, a quiet week): the plain starting view falls back to All time - under the same
     * rule
     */
    #[DataProvider('provideSecretCases')]
    public function testTheThinFallbackToAllTimeShowsNoSecretPuzzle(string $case): void
    {
        $control = $this->seedQualifyingPuzzle(self::CONTROL_NAME, $this->players);
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        // No counted result left: the week and the month are empty
        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true');
        $this->makeSecret($case, $secret);

        self::assertSame(PopularWindow::AllTime, $this->popular->view()->window, 'Precondition: the empty week and month fall back to All time.');

        foreach (['/en/puzzle', '/en/puzzle?period=all-time'] as $url) {
            $html = $this->page($url);
            self::assertStringNotContainsString($secret, $html, "{$url}: the secret puzzle ({$case}) by id.");
            self::assertStringNotContainsString(self::SECRET_NAME, $html, "{$url}: the secret puzzle ({$case}) by name.");
            self::assertStringContainsString('id="puzzle-list-item-' . $control . '"', $html, "{$url}: the visible most-solved puzzle is All time's row.");
        }
    }

    /**
     * A row's "Used at N competitions" names its tags in `title` - cached with the payloads. A tag whose event turned
     * back into a draft after the refresh is not named on the next render: a week row (no event chip) and an All time
     * row
     */
    public function testATagOfAnEventTurnedDraftAfterTheRefreshIsNotNamed(): void
    {
        $tagName = 'Lantern Tag Cup';
        $tagEvent = self::seedPopularEvent('Lantern Tag Cup Event');
        $tagId = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO tag (id, name) VALUES (:id, :name)', ['id' => $tagId, 'name' => $tagName]);
        $this->database->executeStatement('UPDATE competition SET tag_id = :tag WHERE id = :id', ['tag' => $tagId, 'id' => $tagEvent]);

        // A week row without an event chip (its results came through no event) and the most solved puzzle of all time
        $weekRow = self::seedPopularPuzzle('Tagged Week Puzzle', approvedAgo: '-100 days');
        self::seedPopularResults($weekRow, $this->players);
        $allTimeRow = self::seedPopularPuzzle('Tagged All Time Puzzle');
        self::seedAllTimeSolvedCount($allTimeRow);

        foreach ([$weekRow, $allTimeRow] as $puzzleId) {
            $this->database->executeStatement('INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tag, :puzzle)', ['tag' => $tagId, 'puzzle' => $puzzleId]);
        }

        $this->popular->refresh();
        self::assertStringContainsString($tagName, $this->rowOf($this->page('/en/puzzle'), $weekRow), 'Precondition: the week row names the public event\'s tag.');
        self::assertStringContainsString($tagName, $this->rowOf($this->page('/en/puzzle?period=all-time'), $allTimeRow), 'Precondition: the All time row names it.');

        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => $tagEvent]);

        foreach (['/en/puzzle', '/en/puzzle?period=all-time', '/en/puzzle?period=month'] as $url) {
            self::assertStringNotContainsString($tagName, $this->page($url), "{$url} names a draft event's tag from the cache.");
        }
    }

    private function page(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * The row of $puzzleId in $html (its element's markup)
     */
    private function rowOf(string $html, string $puzzleId): string
    {
        $crawler = new Crawler($html);
        $row = $crawler->filter('#puzzle-list-item-' . $puzzleId);
        self::assertCount(1, $row, 'The puzzle is a row of the page.');

        return (string) $row->outerHtml();
    }

    private function assertPresentEverywhere(string $puzzleId): void
    {
        $view = $this->popular->view();
        self::assertSame(PopularWindow::Week, $view->window);
        self::assertNotNull($view->list);

        $entry = $this->entryOf($view, $puzzleId);
        self::assertNotNull($entry, 'Not in the week ranking - the test proves nothing.');
        self::assertSame(PopularChipKind::Event, $entry->chip?->kind);
        self::assertNotNull($this->entryOfList($this->popular->list(PopularWindow::Month)->entries, $puzzleId), 'Not in the month ranking.');

        // The strips as stored (Trending skips the default view's first rows - the page may leave it out there)
        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('popular_puzzles_cache');
        $stored = $pool->getItem(PopularPuzzles::KEY_STRIPS)->get();
        self::assertInstanceOf(PopularStripsPayload::class, $stored);
        self::assertContains($puzzleId, array_column($stored->trending, 'puzzleId'), 'Not in Trending.');
        $strips = $this->popular->strips();
        self::assertContains($puzzleId, $this->idsOf($strips->trending), 'Not in Trending as read.');
        self::assertCount(1, $strips->eventsThisWeek);
        self::assertContains($puzzleId, $this->idsOf($strips->eventsThisWeek[0]->puzzles), 'Not at its event.');

        // The pages: a row of the week and of the month (first render or a "Show more" page), every strip, its event
        $pages = $this->renderedSurfaces();
        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['anonymous: /en/puzzle'] . $pages['anonymous: week, show more'], 'Not a row of the rendered week.');
        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['anonymous: /en/puzzle?period=month'] . $pages['anonymous: month, show more'], 'Not a row of the rendered month.');

        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['anonymous: /en/puzzle?period=all-time'], 'Not a row of the rendered All time.');
        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['signed in: /en/puzzle'], 'Not a row of the signed-in week.');
    }

    /**
     * Every page and answer of the feature a visitor can get, by label - anonymous and signed in
     *
     * @return array<string, string>
     */
    private function renderedSurfaces(): array
    {
        $pages = [];
        $this->client->getCookieJar()->clear();

        foreach (['anonymous', 'signed in'] as $viewer) {
            if ($viewer === 'signed in') {
                TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
            }

            foreach (['/en/puzzle', '/en/puzzle?period=month', '/en/puzzle?period=all-time', '/en/puzzle?period=week'] as $url) {
                $this->client->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $pages["{$viewer}: {$url}"] = (string) $this->client->getResponse()->getContent();
            }

            // Every "Show more" page of both windows, to the end, and All time's next pages (the starting view's rule)
            foreach (['week' => '/en/puzzle-search-items?period=week&offset=10', 'month' => '/en/puzzle-search-items?period=month&offset=10', 'all time' => '/en/puzzle-search-items?offset=20'] as $window => $url) {
                $html = '';
                $pagesRead = 0;

                // All time: the first next pages (the catalogue goes on)
                while ($url !== null && ($window !== 'all time' || $pagesRead++ < 2)) {
                    $this->client->request('GET', $url);
                    self::assertResponseIsSuccessful($url);
                    /** @var array{html: string, nextUrl: null|string, endHtml?: null|string} $answer */
                    $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    $html .= $answer['html'] . ($answer['endHtml'] ?? '');
                    $url = $answer['nextUrl'];
                }

                $pages["{$viewer}: {$window}, show more"] = $html;
            }
        }

        $this->client->getCookieJar()->clear();

        return $pages;
    }

    private function assertAbsentEverywhere(string $puzzleId, string $name): void
    {
        foreach ([null, PopularWindow::Week, PopularWindow::Month, PopularWindow::AllTime] as $window) {
            $view = $this->popular->view($window);
            $serialized = serialize($view);

            self::assertStringNotContainsString($puzzleId, $serialized, 'A secret puzzle\'s id is in the popular view (' . ($window->value ?? 'default') . ').');
            self::assertStringNotContainsString($name, $serialized, 'A secret puzzle\'s name is in the popular view (' . ($window->value ?? 'default') . ').');
        }

        foreach ([PopularWindow::Week, PopularWindow::Month] as $window) {
            $serialized = serialize($this->popular->list($window));
            self::assertStringNotContainsString($puzzleId, $serialized);
            self::assertStringNotContainsString($name, $serialized);
        }

        $strips = serialize($this->popular->strips());
        self::assertStringNotContainsString($puzzleId, $strips);
        self::assertStringNotContainsString($name, $strips);

        $pages = $this->renderedSurfaces();
        self::assertStringContainsString('id="popular-strip-trending"', $pages['anonymous: /en/puzzle'], 'No canary: the page draws no Trending.');

        foreach ($pages as $label => $html) {
            self::assertStringNotContainsString($puzzleId, $html, "A secret puzzle's id is on the page ({$label}).");
            self::assertStringNotContainsString($name, $html, "A secret puzzle's name is on the page ({$label}).");
        }

        // The visible ones are still there - the view itself did not just go empty
        $view = $this->popular->view();
        self::assertSame(PopularWindow::Week, $view->window);
        self::assertGreaterThanOrEqual(PopularWindow::THIN_BELOW, $view->list?->count());
        self::assertNotSame([], $this->popular->strips()->trending);
        self::assertNotSame([], $view->strips->eventsThisWeek);
    }

    /**
     * @param list<string> $players
     */
    private function seedQualifyingPuzzle(string $name, array $players): string
    {
        $puzzleId = self::seedPopularPuzzle($name, approvedAgo: '-3 days');
        self::seedPopularResults($puzzleId, $players, competitionId: $this->eventId);
        self::seedAllTimeSolvedCount($puzzleId);

        return $puzzleId;
    }

    private function makeSecret(string $case, string $puzzleId): void
    {
        $ahead = TestClock::now()->modify('+5 days')->format('Y-m-d H:i:s');

        match ($case) {
            'hide_until' => $this->database->executeStatement('UPDATE puzzle SET hide_until = :ahead WHERE id = :id', ['ahead' => $ahead, 'id' => $puzzleId]),
            'hide_image_until' => $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :ahead WHERE id = :id', ['ahead' => $ahead, 'id' => $puzzleId]),
            'unapproved' => $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => $puzzleId]),
            // The round's own secret, revealed by hand only (not "hide everywhere"): the puzzle's columns stay empty
            'round' => $this->roundRow($puzzleId, "hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'entirely', reveal_mode = 'manual'"),
            'round_picture' => $this->roundRow($puzzleId, "hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'image_only', reveal_mode = 'manual'"),
            'unboxed' => $this->unboxedRound($puzzleId, unboxed: true),
            default => self::fail("Unknown case {$case}"),
        };
    }

    private function makeVisible(string $case, string $puzzleId): void
    {
        match ($case) {
            'hide_until' => $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => $puzzleId]),
            'hide_image_until' => $this->database->executeStatement('UPDATE puzzle SET hide_image_until = NULL WHERE id = :id', ['id' => $puzzleId]),
            'unapproved' => $this->database->executeStatement('UPDATE puzzle SET approved = true WHERE id = :id', ['id' => $puzzleId]),
            'round', 'round_picture' => $this->roundRow($puzzleId, 'hide_until_round_starts = false'),
            'unboxed' => $this->unboxedRound($puzzleId, unboxed: false),
            default => self::fail("Unknown case {$case}"),
        };
    }

    /**
     * The puzzle's row in a round of the event (made on first use), changed by $set
     */
    private function roundRow(string $puzzleId, string $set): int
    {
        $rowId = $this->database->fetchOne('SELECT id FROM competition_round_puzzle WHERE puzzle_id = :id', ['id' => $puzzleId]);

        if ($rowId === false) {
            $rowId = self::seedPopularRoundPuzzle($this->eventId, $puzzleId);
        }

        return (int) $this->database->executeStatement("UPDATE competition_round_puzzle SET {$set} WHERE id = :id", ['id' => $rowId]);
    }

    /**
     * An unboxed round of the event holding the puzzle, its results never published (or a plain round)
     */
    private function unboxedRound(string $puzzleId, bool $unboxed): int
    {
        $this->roundRow($puzzleId, 'hide_until_round_starts = false');

        return (int) $this->database->executeStatement(
            'UPDATE competition_round SET unboxed = :unboxed, results_first_published_at = NULL WHERE id = (SELECT round_id FROM competition_round_puzzle WHERE puzzle_id = :id)',
            ['unboxed' => $unboxed ? 'true' : 'false', 'id' => $puzzleId],
        );
    }

    private function entryOf(PopularPuzzlesView $view, string $puzzleId): null|PopularPuzzle
    {
        return $this->entryOfList($view->list->entries ?? [], $puzzleId);
    }

    /**
     * @param list<PopularPuzzle> $entries
     */
    private function entryOfList(array $entries, string $puzzleId): null|PopularPuzzle
    {
        foreach ($entries as $entry) {
            if ($entry->puzzle->puzzleId === $puzzleId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param list<PopularStripPuzzle> $cards
     * @return list<string>
     */
    private function idsOf(array $cards): array
    {
        return array_map(static fn (PopularStripPuzzle $card): string => $card->puzzle->puzzleId, $cards);
    }
}
