<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Services\PuzzleSearchFallback;
use SpeedPuzzling\Web\Tests\ChangesPuzzleRecords;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\KnowsSearchWords;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * What the site search and the puzzle database do when nothing is found as typed (docs/features/site-search.md, "Nothing
 * found as typed"): the same words in any order, then the text with its typing mistakes repaired.
 */
final class SearchFallbackTest extends WebTestCase
{
    use ChangesPuzzleRecords;
    use InteractsWithLiveComponents;
    use KnowsSearchWords;
    use QueryCountAssertions;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);

        self::renamePuzzle(PuzzleFixture::PUZZLE_500_01, 'Velvet Walrus');
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_02, 'Velvet Walruses');
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_03, 'Walrus on the Ice');
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_04, 'Walrus Harbour');
        self::renamePuzzle(PuzzleFixture::PUZZLE_500_05, 'Walrus Parade');
        self::renamePuzzle(PuzzleFixture::PUZZLE_1000_01, 'Walrus Choir');
        self::buildSearchWords();
    }

    public function testTheSameWordsInAnotherOrderAreFoundWithoutAWord(): void
    {
        $page = $this->results('walrus velvet');

        // Every word whole before the start of one
        self::assertSame(['Velvet Walrus', 'Velvet Walruses'], $page->filter('[data-site-search-group="puzzles"] .puzzle-row-name')->each(static fn (Crawler $title): string => $title->text()));
        self::assertNull($this->line($page));
        self::assertSame(['Velvet', 'Walrus'], $page->filter('.ss-row')->first()->filter('.search-highlight')->each(static fn (Crawler $mark): string => $mark->text()));
        self::assertSame(2, $this->loggedCount('walrus velvet'));

        // All words in one name - and never with a repaired one
        self::assertCount(1, $this->results('walrus harbour choir')->filter('.ss-none'));
        self::assertCount(1, $this->results('walrsu velvet')->filter('.ss-none'));
    }

    public function testATypingMistakeIsRepairedAndSaid(): void
    {
        $page = $this->results('Velvet Warlus');

        self::assertSame('No matches for “Velvet Warlus”. Showing results for “velvet walrus”.', $this->line($page));
        self::assertSame('/en/puzzle-add', $page->filter('.ss-repair a')->attr('href'));
        self::assertCount(2, $page->filter('[data-site-search-group="puzzles"] .ss-row'));
        self::assertSame('Velvet Walrus', $page->filter('.ss-row .search-highlight')->first()->text());
        self::assertSame(0, $this->loggedCount('Velvet Warlus'), 'The typed text found nothing by itself');

        // The search page renders it in its place, before the results' listbox
        $page = $this->browser->request('GET', '/en/search?q=velvet+warlus');
        self::assertSame('Velvet Walrus', $page->filter('.ss-repair:not([hidden]) ~ .ss-results .puzzle-row-name')->first()->text());
        // The typed text is printed as text
        $this->browser->request('GET', '/en/search/results?q=' . rawurlencode('velvet <warlus>'));
        self::assertStringContainsString('velvet &lt;warlus&gt;', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('<warlus>', (string) $this->browser->getResponse()->getContent());

        // Found as typed: nothing is said
        self::assertNull($this->line($this->results('velvet walrus')));
    }

    public function testABrandIsFoundToo(): void
    {
        $page = $this->results('ravensburgr');

        self::assertSame('Ravensburger', $page->filter('[data-site-search-group="brands"] .ss-row-title')->text());
        self::assertStringContainsString('“ravensburger”', (string) $this->line($page));
        self::assertGreaterThan(0, $page->filter('[data-site-search-group="puzzles"] .ss-row')->count());
        // The chips work on the repaired text
        self::assertCount(0, $this->results('ravensburgr', '&type=brands')->filter('[data-site-search-group="puzzles"]'));
    }

    public function testPeopleAreNeverRepaired(): void
    {
        $this->database->executeStatement("UPDATE player SET name = 'Velvet Warluss' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);

        // Somebody is found as typed: no repair
        self::assertCount(1, $this->results('velvet warluss')->filter('[data-site-search-group="players"]'));
        self::assertNull($this->line($this->results('velvet warluss')));

        // A search for people, and a player's code
        self::assertCount(1, $this->results('velvet warlus', '&type=players')->filter('.ss-row'));
        self::assertCount(1, $this->results('velvet wlarus', '&type=players')->filter('.ss-none'));
        self::assertCount(1, $this->results('#walrsu')->filter('.ss-none'));
    }

    public function testASecretPuzzleIsNoRepair(): void
    {
        // Hidden after the list was built, so the list still holds its words
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2999-01-01' WHERE id IN (:one, :two)", ['one' => PuzzleFixture::PUZZLE_500_01, 'two' => PuzzleFixture::PUZZLE_500_02]);

        foreach (['velvet warlus', 'walrus velvet'] as $typed) {
            $page = $this->results($typed);
            self::assertCount(1, $page->filter('.ss-none'), $typed);
            self::assertNull($this->line($page), $typed);
        }
    }

    public function testThePuzzleDatabase(): void
    {
        $component = $this->createLiveComponent(PuzzleSearch::class, [], $this->browser);
        $component->setRouteLocale('en');
        $component->set('search', 'velvet warlus');
        $page = $component->render()->crawler();

        self::assertStringContainsString('No matches for “velvet warlus”. Showing results for “velvet walrus”.', $page->filter('#puzzle-search-repair')->text());
        self::assertSame('2 puzzles', $page->filter('#puzzle-search-count')->text());
        self::assertSame(0, $this->loggedCount('velvet warlus'));

        // The filters stay: nothing of 1000 pieces
        $component->set('pieces', '1000');
        $page = $component->render()->crawler();
        self::assertCount(0, $page->filter('#puzzle-search-repair'));
        self::assertCount(1, $page->filter('[data-testid="nothing-found"]'));

        $component->set('pieces', null);
        $component->set('search', 'walrus velvet');
        $page = $component->render()->crawler();
        self::assertCount(0, $page->filter('#puzzle-search-repair'));
        self::assertSame('2 puzzles', $page->filter('#puzzle-search-count')->text());
        self::assertSame(2, $this->loggedCount('walrus velvet'));
    }

    public function testTheNextPagesGoOnWithTheSameText(): void
    {
        $this->manyPuzzles('Velvet Walrus', PuzzleSearchCriteria::PAGE_SIZE - 1);
        $component = $this->createLiveComponent(PuzzleSearch::class, [], $this->browser);
        $component->setRouteLocale('en');

        $nextPages = [];

        foreach (['velvet warlus', 'walrus velvet'] as $typed) {
            $component->set('search', $typed);
            $nextPages[$typed] = (string) $component->render()->crawler()->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url');
        }

        foreach ($nextPages as $typed => $url) {
            $this->browser->request('GET', $url);
            /** @var array{html: string, hasMore: bool} $answer */
            $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

            self::assertStringContainsString('<span class="search-highlight">', $answer['html'], $typed);
            self::assertFalse($answer['hasMore'], $typed);
        }
    }

    public function testWhatTakesTooLongIsNothingFound(): void
    {
        $fallback = self::getContainer()->get(PuzzleSearchFallback::class);
        $asked = [];
        $slowInAnyOrder = true;
        /** @param non-empty-list<string> $texts */
        $countEach = function (array $texts, bool $inAnyOrder) use (&$asked, &$slowInAnyOrder): array {
            $asked[] = $inAnyOrder;
            $this->database->executeQuery('SELECT pg_sleep(:seconds)', ['seconds' => $inAnyOrder === $slowInAnyOrder ? 5 : 0]);

            return array_map(static fn (): int => $inAnyOrder ? 0 : 1, $texts);
        };
        $limit = $this->database->fetchOne('SHOW statement_timeout');

        self::assertNull($fallback->find('velvet warlus', $countEach));
        $slowInAnyOrder = false;
        self::assertNull($fallback->find('velvet warlus', $countEach));
        self::assertSame([true, true, false], $asked, 'No second try after the first one is stopped');

        // The connection goes on with its own limit, and the search with it
        self::assertSame($limit, $this->database->fetchOne('SHOW statement_timeout'));
        self::assertNotNull($this->line($this->results('velvet warlus')));
    }

    public function testTheCost(): void
    {
        $costs = [
            // Puzzles, players, artists, brands, organizers, events
            'velvet walrus' => 6 + 1,
            // One word: nothing to put in another order, and no word near it
            'zyxwvut' => 6,
            // Any order is one statement more
            'zyxwvut walrus' => 6 + 1,
            // ... finding something: the puzzles
            'walrus velvet' => 6 + 1 + 1,
            // A repair that finds nothing: which of the texts finds puzzles is one more
            'parade warlus' => 6 + 1 + 1,
            // One that does: the puzzles, their boxes, artists and brands
            'velvet warlus' => 6 + 1 + 1 + 4,
        ];

        foreach ($costs as $typed => $statements) {
            $this->startCountingQueries($this->browser);
            $this->results($typed);

            // Without the time limits' own statements; the search log's INSERT runs after the response
            $executed = array_values(array_filter($this->executedSql($this->browser), static fn (string $sql): bool => preg_match('/search_query_log|SAVEPOINT|TRANSACTION|ROLLBACK|statement_timeout/i', $sql) === 0));
            self::assertCount($statements, $executed, $typed . "\n" . implode("\n", $executed));
        }
    }

    private function results(string $typed, string $more = ''): Crawler
    {
        $page = $this->browser->request('GET', '/en/search/results?q=' . rawurlencode($typed) . $more);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function line(Crawler $page): null|string
    {
        return $page->filter('.ss-repair')->attr('data-text');
    }

    private function loggedCount(string $typed): mixed
    {
        return $this->database->fetchOne('SELECT result_count FROM search_query_log WHERE query = :query', ['query' => $typed]);
    }

    private function manyPuzzles(string $name, int $count): void
    {
        $this->database->executeStatement(<<<'SQL'
INSERT INTO puzzle (id, name, pieces_count, approved, manufacturer_id, search_names, is_available, added_at, alternative_names)
SELECT gen_uuid_v7(), :name || ' ' || n, 500, true, puzzle.manufacturer_id, E'\n' || lower(:name) || ' ' || n || E'\n', false, puzzle.added_at, puzzle.alternative_names
FROM puzzle CROSS JOIN generate_series(1, :count::int) AS n
WHERE puzzle.id = :id
SQL, ['name' => $name, 'count' => $count, 'id' => PuzzleFixture::PUZZLE_500_01]);
    }
}
