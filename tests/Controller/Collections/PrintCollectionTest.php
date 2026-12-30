<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The owner's collection on paper (docs/design-system/long-lists.md "Printing"). Which page offers it: CollectionWindowTest; which
 * puzzles the page sends along: FarRowsScriptTest.
 */
final class PrintCollectionTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PRINT = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '/print';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheWholeListAndTheChosenPuzzlesInTheirOrder(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE collection_item SET comment = 'Top <shelf>' WHERE collection_id = :list AND puzzle_id = :puzzle",
            ['list' => CollectionFixture::COLLECTION_PUBLIC, 'puzzle' => PuzzleFixture::PUZZLE_1000_05],
        );
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $page = $this->browser->request('GET', self::PRINT);

        self::assertResponseIsSuccessful();
        $headers = $this->browser->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('no-store') && $headers->hasCacheControlDirective('private'));
        self::assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
        self::assertCount(0, $page->filter('nav, footer, link[rel="stylesheet"]'));

        $all = self::puzzlesOf($page);
        self::assertCount(8, $all);
        self::assertSame('8 puzzles', $page->filter('[data-testid="collection-print-count"]')->text());
        self::assertCount(1, $page->filter('[data-testid="collection-print"]'));

        $row = $page->filter('[data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_05 . '"]');
        self::assertSame('Puzzle 10', $row->filter('b')->text());
        self::assertStringContainsString('1000 pieces', $row->filter('span')->text());
        self::assertSame('Top <shelf>', $row->filter('em')->text());
        // Paper waits for no picture that comes only when it is scrolled to
        self::assertCount(0, $page->filter('img[loading="lazy"]'));

        // As the page has them now; one of another list and one that has left are not there
        $chosen = [$all[5], $all[0], $all[3]];
        $page = $this->browser->request('POST', self::PRINT, ['puzzles' => implode(',', [...$chosen, PuzzleFixture::PUZZLE_9000])]);
        self::assertSame($chosen, self::puzzlesOf($page));
        self::assertSame('3 of 8 puzzles', $page->filter('[data-testid="collection-print-count"]')->text());

        // Nothing chosen; and nothing that fits the filters
        self::assertSame($all, self::puzzlesOf($this->browser->request('POST', self::PRINT, ['puzzles' => ''])));
        $page = $this->browser->request('POST', self::PRINT, ['puzzles' => 'none']);
        self::assertSame([], self::puzzlesOf($page));
        self::assertStringContainsString('No puzzles to print.', $page->text());
        self::assertCount(0, $page->filter('[data-testid="collection-print"]'));

        $this->browser->request('GET', '/en/collection/__system_collection__/print');
        self::assertResponseIsSuccessful();
    }

    /** Whoever may see the collection, a guest too - without the owner's comments. Anybody else is told it is not there */
    public function testWhoeverMaySeeItPrintsIt(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection_item SET comment = 'Top shelf', copies = 3 WHERE player_id = :id", ['id' => self::OWNER]);
        $main = '/en/main-collection-print/' . self::OWNER;

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $this->browser->restart();

            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
            $database->executeStatement("UPDATE collection SET visibility = 'public' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_PUBLIC]);

            foreach ([self::PRINT => '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, $main => '/en/puzzle-collection/' . self::OWNER] as $print => $back) {
                $page = $this->browser->request('GET', $print);
                self::assertResponseIsSuccessful();
                self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
                self::assertGreaterThan(0, count(self::puzzlesOf($page)));
                self::assertStringNotContainsString('Top shelf', $page->html());
                self::assertStringContainsString('3 copies', $page->text());
                self::assertSame($back, $page->filter('.controls a')->attr('href'));
            }

            $chosen = array_slice(self::puzzlesOf($this->browser->request('GET', self::PRINT)), 0, 2);
            self::assertSame($chosen, self::puzzlesOf($this->browser->request('POST', self::PRINT, ['puzzles' => implode(',', $chosen)])));

            $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'private' WHERE id = :id", ['id' => self::OWNER]);
            $database->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_PUBLIC]);

            foreach ([self::PRINT, $main, '/en/collection/what/print', '/en/main-collection-print/what'] as $print) {
                $this->browser->request('GET', $print);
                self::assertResponseStatusCodeSame(404, $print);
                $this->browser->request('POST', $print, ['puzzles' => PuzzleFixture::PUZZLE_1000_05]);
                self::assertResponseStatusCodeSame(404, $print);
            }
        }

        $this->browser->restart();
        $this->browser->request('GET', '/en/collection/__system_collection__/print');
        self::assertResponseStatusCodeSame(404, 'A guest has none.');
    }

    /** On a list of wishes the number of copies is nowhere to be read (CollectionType) */
    public function testNoCopiesOfPuzzlesNobodyHas(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE collection_item SET copies = 3 WHERE player_id = :id', ['id' => self::OWNER]);
        $database->executeStatement("UPDATE collection SET type = 'wishlist' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        TestingLogin::asPlayer($this->browser, self::OWNER);

        self::assertStringNotContainsString('3 copies', $this->browser->request('GET', self::PRINT)->text());
    }

    /**
     * @return list<string>
     */
    private static function puzzlesOf(Crawler $page): array
    {
        return $page->filter('li[data-puzzle-id]')->each(static fn (Crawler $row): string => (string) $row->attr('data-puzzle-id'));
    }
}
