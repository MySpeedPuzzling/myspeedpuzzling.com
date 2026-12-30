<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A puzzle found by the site search is the same row as in every other list (docs/features/site-search.md): the viewer's tick or
 * heart and the difficulty on the picture, how often it was solved as a sign with a number. A tap opens the puzzle's page.
 */
final class SiteSearchPuzzleRowsTest extends WebTestCase
{
    public function testAGuestSeesTheFactsAndNoMarks(): void
    {
        $rows = $this->rows(null);

        self::assertCount(0, $rows->filter('.puzzle-row-mark, .diff-corner, .puzzle-row-fact-mine'));
        self::assertGreaterThan(0, $rows->filter('.puzzle-solved-times .own-icon')->count());
    }

    public function testTheRowsSayWhatTheOtherListsSay(): void
    {
        $solved = $wished = $timed = 0;

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE => true, PlayerFixture::PLAYER_REGULAR => false] as $player => $isMember) {
            $rows = $this->rows($player);
            $ids = $rows->each(static fn (Crawler $row): string => basename((string) $row->attr('href')));
            $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId($player);
            $times = self::getContainer()->get(GetPlayerBestSoloTimes::class)->forPuzzles($player, $ids);

            foreach ($ids as $index => $id) {
                $row = $rows->eq($index);
                $expected = $statuses->isSolved($id) ? ['solved'] : ($statuses->isWished($id) ? ['wishlist'] : []);
                self::assertSame($expected, $row->filter('.puzzle-row-mark [data-mark]')->extract(['data-mark']), $id);
                self::assertCount(isset($times[$id]) ? 1 : 0, $row->filter('.puzzle-row-fact-mine'), $id);
                self::assertCount($isMember ? 1 : 0, $row->filter('.diff-corner'), 'The difficulty is for members');
                $solved += (int) ($expected === ['solved']);
                $wished += (int) ($expected === ['wishlist']);
                $timed += (int) isset($times[$id]);
            }
        }

        self::assertGreaterThan(0, $solved, 'Premise: a solved puzzle is found');
        self::assertGreaterThan(0, $wished, 'Premise: a puzzle wished for is found');
        self::assertGreaterThan(0, $timed, 'Premise: a puzzle with a time of the viewer is found');
    }

    public function testTheWholeRowIsOneLinkThatSaysTheNameOnce(): void
    {
        foreach ($this->rows(PlayerFixture::PLAYER_WITH_STRIPE)->each(static fn (Crawler $row): Crawler => $row) as $row) {
            self::assertStringContainsString('/puzzle/', (string) $row->attr('href'));
            self::assertCount(0, $row->filter('a a, button'), 'A link in a link');
            self::assertSame([], array_filter($row->filter('img')->extract(['alt'])), 'The name stands beside the picture');
        }
    }

    public function testTheTypedTextIsMarkedInTheNameAndTheCode(): void
    {
        $browser = self::createClient();
        $marked = static fn (string $typed, string $where): array => $browser->request('GET', '/en/search/results?type=puzzles&q=' . $typed)->filter("[data-site-search-group=\"puzzles\"] {$where} .search-highlight")->extract(['_text']);

        self::assertSame(['17481'], $marked('17481', '.puzzle-row-meta'));
        $names = $marked('puzzle', '.puzzle-row-name');
        self::assertNotEmpty($names);
        self::assertSame(array_fill(0, count($names), 'Puzzle'), $names);
        self::assertStringNotContainsString('&lt;span', (string) $browser->getResponse()->getContent());
    }

    private function rows(null|string $player): Crawler
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        $rows = $browser->request('GET', '/en/search/results?q=puzzle&type=puzzles')->filter('[data-site-search-group="puzzles"] a.ss-row');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $rows->count());

        return $rows;
    }
}
