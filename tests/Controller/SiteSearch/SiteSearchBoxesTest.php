<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A box with several puzzles in the site search (docs/features/site-search.md "Puzzles")
 */
final class SiteSearchBoxesTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
    }

    public function testABoxStandsAboveItsPuzzles(): void
    {
        $boxId = $this->box([self::A, self::B, self::C], 'Ukiyo-E <Trio>', new PuzzleNames([new PuzzleName('Holzschnitte', 'de')]));
        $page = $this->find('ukiyo-e');

        $rows = $page->filter('[data-site-search-group="puzzles"] .ss-row');
        self::assertCount(4, $rows);
        $box = $rows->eq(0);
        self::assertSame('site-search-box', $box->attr('data-testid'));
        self::assertSame('/en/box/' . $boxId, $box->attr('href'));
        self::assertSame('Ukiyo-E <Trio>', $box->filter('.ss-row-title')->text());
        self::assertSame('Ukiyo-E', $box->filter('.search-highlight')->text());
        $facts = fn (): string => $this->find('ukiyo-e')->filter('[data-testid="site-search-box"] .ss-row-meta')->last()->text();
        $brand = $this->database->fetchOne('SELECT name FROM manufacturer WHERE id = (SELECT manufacturer_id FROM puzzle WHERE id = :id)', ['id' => self::A]);
        self::assertIsString($brand);
        $this->database->executeStatement('UPDATE puzzle SET manufacturer_id = (SELECT manufacturer_id FROM puzzle WHERE id = :a) WHERE id IN (:b, :c)', ['a' => self::A, 'b' => self::B, 'c' => self::C]);
        self::assertSame('3 puzzles · 500 pieces each · ' . $brand, $facts());
        // Of several brands none is said
        $this->database->executeStatement('UPDATE puzzle SET manufacturer_id = (SELECT id FROM manufacturer WHERE name <> :brand ORDER BY id LIMIT 1) WHERE id = :c', ['brand' => $brand, 'c' => self::C]);
        self::assertSame('3 puzzles · 500 pieces each', $facts());
        // The chip counts puzzles
        self::assertSame(3, $this->results('ukiyo-e')->count(SiteSearchResults::PUZZLES));

        // By another of its names too, and by nothing that is not one
        self::assertStringContainsString('Holzschnitte', $this->find('holzschnitte')->filter('[data-testid="site-search-box"]')->text());
        self::assertCount(0, $this->find('puzzle')->filter('[data-testid="site-search-box"]'));
        self::assertCount(1, $this->browser->request('GET', '/en/search?q=ukiyo-e')->filter('[data-testid="site-search-box"]'));
    }

    public function testABoxWithAHiddenPuzzleTellsNothingOfIt(): void
    {
        $boxId = $this->box([self::A, self::B, self::C], 'Lantern Nights');
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'photo-of-the-box.jpg'");
        self::assertStringContainsString('photo-of-the-box', $this->find('lantern')->html());

        foreach (['hide_until', 'hide_image_until'] as $hidden) {
            $this->database->executeStatement("UPDATE puzzle SET {$hidden} = " . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => self::B]);
            $page = $this->find('lantern');
            // The photo shows every puzzle inside
            self::assertStringContainsString('2 puzzles', $page->filter('[data-testid="site-search-box"]')->text());
            self::assertStringNotContainsString('photo-of-the-box', $page->html());
            self::assertStringNotContainsString(self::B, $page->html());
            $this->database->executeStatement("UPDATE puzzle SET {$hidden} = NULL");
        }

        // One left to show is no box
        $this->database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id IN (:b, :c)", ['b' => self::B, 'c' => self::C]);
        $html = $this->find('lantern')->html();
        self::assertStringNotContainsString($boxId, $html);
        self::assertStringNotContainsString('Lantern Nights', $html);
    }

    public function testAFewBoxesAndTheRestBehindTheChip(): void
    {
        foreach (['Winter Lights' => [self::A, self::B], 'Winter Lights Two' => [self::A, self::C], 'Winter Lights Three' => [self::B, self::C], 'Old Winter Lights' => [self::A, self::B, self::C]] as $name => $puzzleIds) {
            $this->box($puzzleIds, $name);
        }

        $names = static fn (SiteSearchResults $results): array => array_map(static fn (PuzzleBoxView $box): string => $box->name, $results->boxes);
        $all = $this->results('winter lights');
        self::assertCount(SiteSearch::BOXES_LIMIT, $all->boxes);
        self::assertSame('Winter Lights', $names($all)[0], 'the whole name first');
        // A box named exactly as typed brings the puzzles up like a puzzle of that name
        self::assertSame(SiteSearchResults::PUZZLES, $all->order[0]);
        self::assertCount(4, $this->results('winter lights', SiteSearchResults::PUZZLES)->boxes);
        self::assertCount(4, $this->find('winter lights', '&type=puzzles')->filter('[data-testid="site-search-box"]'));
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function box(array $puzzleIds, string $name, PuzzleNames $otherNames = new PuzzleNames()): string
    {
        return PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), $puzzleIds, $name, alternativeNames: $otherNames);
    }

    private function find(string $text, string $more = ''): Crawler
    {
        $page = $this->browser->request('GET', '/en/search/results?q=' . rawurlencode($text) . $more);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function results(string $text, string $type = SiteSearchResults::ALL): SiteSearchResults
    {
        return self::getContainer()->get(SiteSearch::class)->search($text, 'en', $type);
    }
}
