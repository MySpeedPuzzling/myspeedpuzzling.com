<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The box strip of the puzzle page (docs/features/multi-box/README.md "On the puzzle page")
 */
final class PuzzleBoxStripTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_1000_01;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database()->executeStatement("UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true, image = 'box-picture-' || id || '.jpg' WHERE id IN (:a, :b, :c, :d)", ['a' => self::A, 'b' => self::B, 'c' => self::C, 'd' => self::D]);
    }

    public function testThePageLinksTheOtherPuzzlesOfItsBox(): void
    {
        self::assertCount(0, $this->page(self::A)->filter('.puzzle-box'), 'a puzzle sold alone has no strip');

        $this->box([self::A, self::B, self::C, self::D], 'Happy Days No6');
        $url = '/en/puzzle/' . self::B . '?return=/en/puzzle&return_title=Puzzles';
        $strip = $this->browser->request('GET', $url)->filter('.puzzle-box');
        self::assertResponseIsSuccessful();

        self::assertSame('Happy Days No6', $strip->filter('.puzzle-box-name')->text());
        self::assertStringStartsWith('/en/box/', (string) $strip->filter('.puzzle-box-head')->attr('href'));
        self::assertSame('2 of 4', $strip->filter('.puzzle-box-count')->text());
        self::assertSame('Happy Days No6: 4 puzzles in this box', $strip->attr('aria-label'));
        $tiles = $strip->filter('.puzzle-box-tile');
        self::assertCount(4, $tiles);
        self::assertSame('page', $tiles->eq(1)->attr('aria-current'));
        self::assertNull($tiles->eq(0)->attr('aria-current'));

        foreach ([self::A, self::B, self::C, self::D] as $index => $puzzleId) {
            self::assertStringContainsString($puzzleId, (string) $tiles->eq($index)->attr('href'));
            self::assertStringContainsString('return=/en/puzzle', (string) $tiles->eq($index)->attr('href'), 'the way back stays');
            self::assertSame('replace', $tiles->eq($index)->attr('data-turbo-action'));
            self::assertNotNull($tiles->eq($index)->attr('style'));
        }

        self::assertCount(0, $strip->filter('.puzzle-box-solved'), 'a guest solved nothing');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertGreaterThan(0, $this->page(self::B)->filter('.puzzle-box-solved')->count());
    }

    public function testSecretAndUnapprovedPuzzlesAreNotEvenCounted(): void
    {
        $this->database()->executeStatement('UPDATE puzzle SET approved = true, hide_until = NULL, hide_image_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1000_02]);
        $this->box([self::A, self::B, self::C, self::D, PuzzleFixture::PUZZLE_1000_02]);
        $soon = TestClock::SQL_NOW . " + INTERVAL '2 days'";
        $set = fn (string $change, string $id): int|string => $this->database()->executeStatement("UPDATE puzzle SET $change WHERE id = :id", ['id' => $id]);

        $set("hide_until = $soon", self::B);
        $set('approved = false', self::C);
        $set("hide_image_until = $soon", self::D);
        $strip = $this->page(self::A)->filter('.puzzle-box');
        $html = $strip->html();

        self::assertSame('1 of 2', $strip->filter('.puzzle-box-count')->text());
        self::assertStringContainsString(PuzzleFixture::PUZZLE_1000_02, $html);
        self::assertStringNotContainsString(self::B, $html);
        self::assertStringNotContainsString(self::C, $html);
        self::assertStringNotContainsString(self::D, $html, 'its box would tell what the hidden picture is');

        self::assertCount(0, $this->page(self::D)->filter('.puzzle-box'));

        $set('approved = false', PuzzleFixture::PUZZLE_1000_02);
        self::assertCount(0, $this->page(self::A)->filter('.puzzle-box'), 'nobody else to show');
    }

    public function testOnePuzzleLeftToShowIsCountedInTheSingular(): void
    {
        $this->box([self::A, new PuzzleBoxPlace(self::B, wholeAsOne: true)]);

        foreach ([self::A, self::B] as $puzzleId) {
            $strip = $this->page($puzzleId)->filter('.puzzle-box');
            self::assertSame('1 puzzle', $strip->filter('.puzzle-box-count')->text());
            self::assertStringEndsWith('1 puzzle in this box', (string) $strip->attr('aria-label'));
        }
    }

    public function testABigBoxShowsNumbersAndItsWholePictureApart(): void
    {
        $days = [
            PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_1000_01,
            PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1000_04,
        ];
        $places = array_map(static fn (string $id, int $index): PuzzleBoxPlace => new PuzzleBoxPlace($id, 'Day ' . ($index + 11)), $days, array_keys($days));
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->box([...$places, new PuzzleBoxPlace(PuzzleFixture::PUZZLE_4000, wholeAsOne: true)], 'Advent');

        $strip = $this->page(self::B)->filter('.puzzle-box');
        self::assertCount(1, $strip->filter('.puzzle-box-numbers'));
        self::assertSame(['11', '12', '13', '14', '15', '16', '17'], $strip->filter('.puzzle-box-tile > [aria-hidden]')->each(static fn (Crawler $tile): string => $tile->text()));
        self::assertSame('7 puzzles', $strip->filter('.puzzle-box-count')->text());
        self::assertSame('All of them as one picture', $strip->filter('.puzzle-box-whole')->text());

        $whole = $this->page(PuzzleFixture::PUZZLE_4000)->filter('.puzzle-box');
        self::assertSame('7 puzzles', $whole->filter('.puzzle-box-count')->text());
        self::assertSame('page', $whole->filter('.puzzle-box-whole')->attr('aria-current'));
    }

    public function testABoxCostsNoMoreStatementsThanNone(): void
    {
        $url = '/en/puzzle/' . self::A;
        $without = $this->measure($url);
        $this->box([self::A, self::B, self::C, self::D]);
        $this->box([self::A, PuzzleFixture::PUZZLE_1000_02], 'Another');

        self::assertSame($without, $this->measure($url));
        self::assertCount(2, $this->browser->getCrawler()->filter('.puzzle-box'));
    }

    public function testTheBoxHasItsOwnPage(): void
    {
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $boxId = $this->box([self::A, self::B, new PuzzleBoxPlace(self::D, wholeAsOne: true)], 'Happy <b>Days</b>');
        $url = '/en/box/' . $boxId;
        $page = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('Happy <b>Days</b>', $page->filter('h1')->text());
        self::assertCount(2, $page->filter('.puzzle-box-card'));
        self::assertCount(1, $page->filter('.puzzle-box-whole'));
        self::assertCount(0, $page->filter('.puzzle-box-progress'), 'a guest solved nothing');
        self::assertStringContainsString('return=' . $url, (string) $page->filter('.puzzle-box-card')->attr('href'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->browser->request('GET', $url);
        self::assertStringContainsString(' of 2 solved', $page->filter('.puzzle-box-page')->text());
        self::assertGreaterThan(0, $page->filter('.puzzle-box-card .puzzle-box-solved')->count());

        // A secret puzzle is not told, and a box with one puzzle left is no page
        $this->database()->executeStatement("UPDATE puzzle SET hide_until = '2199-01-01' WHERE id = :id", ['id' => self::B]);
        $page = $this->browser->request('GET', $url);
        self::assertStringNotContainsString(self::B, $page->filter('.puzzle-box-page')->html());
        $this->database()->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::D]);
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', '/en/box/' . self::A);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param list<string|PuzzleBoxPlace> $puzzles
     */
    private function box(array $puzzles, string $name = 'Happy Days'): string
    {
        return PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), $puzzles, $name);
    }

    private function page(string $puzzleId): Crawler
    {
        $crawler = $this->browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function measure(string $url): int
    {
        $this->browser->request('GET', $url);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($this->browser);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
