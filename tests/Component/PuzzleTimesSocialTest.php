<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\RelaxSolveSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The puzzle page's leaderboard and "Solved in relax mode" carry each row's compact applause + comments control
 * (docs/features/home-feed/phase-3-reactions-share.md "Everywhere", 2026-12-11) - the control of the result the row
 * opens, with an id of that result, so a Live re-render (a tab switch, "Show more") never keeps one row's control on
 * another row; the viewer's own row shows counts only (nothing at 0); a guest's sign-in returns to the puzzle.
 */
final class PuzzleTimesSocialTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use RelaxSolveSeeding;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testEveryRowCarriesTheControlOfTheResultItOpensAcrossReRenders(): void
    {
        $relax = $this->seedRelaxSolve(PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_1000_01);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => PuzzleFixture::PUZZLE_1000_01, 'piecesCount' => 1000, 'category' => 'solo'], $this->browser);
        $component->setRouteLocale('en');

        $solo = $component->render()->crawler();
        $this->assertEveryRowCarriesItsOwnControl($solo, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertCount(1, $solo->filter('#relax-row-' . $relax->id->toString() . ' #sc-relax-' . $relax->id->toString() . ' button.rx-clap'), 'The relax row has no applause toggle');

        // Another tab, then back: the controls follow their rows
        $this->assertEveryRowCarriesItsOwnControl($component->call('changeResultsCategory', ['category' => 'duo'])->render()->crawler(), PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->assertEveryRowCarriesItsOwnControl($component->call('changeResultsCategory', ['category' => 'solo'])->render()->crawler(), PlayerFixture::PLAYER_WITH_FAVORITES);
    }

    public function testAGuestsSignInReturnsToThePuzzle(): void
    {
        $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => 500, 'category' => 'solo'], $this->browser);
        $component->setRouteLocale('en');
        $rows = $component->render()->crawler()->filter('tr.lb-row');
        self::assertGreaterThan(0, $rows->count());
        // A guest sees a control only above 0 - none on the fixtures
        self::assertCount(0, $rows->filter('.social-compact'));

        $timeId = self::linkedTimeOf($rows->first());
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (gen_uuid_v7(), :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['time' => $timeId, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $crawler = $component->refresh()->render()->crawler();
        $signIn = $crawler->filter('#sc-lb-' . $timeId . ' a.rx-clap');
        self::assertCount(1, $signIn);
        self::assertStringContainsString('return=/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, (string) $signIn->attr('href'));
        // The row with a number, and no other, says how many digits need room with large letters (_times.scss)
        self::assertSame(['--times-applause-digits: 1'], $crawler->filter('tr.lb-row[style]')->extract(['style']));
        self::assertSame($timeId, self::linkedTimeOf($crawler->filter('tr.lb-row[style]')));

        // The comments are counted apart: the hands keep room for three digits, the bubble does not
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) SELECT gen_uuid_v7(), :time, :player, 'Well done', " . TestClock::SQL_NOW . ' FROM generate_series(1, 12)',
            ['time' => $timeId, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $crawler = $component->refresh()->render()->crawler();
        self::assertSame(['--times-applause-digits: 1; --times-comments-digits: 2'], $crawler->filter('tr.lb-row[style]')->extract(['style']));

        // Somebody who hid applause sees the comments only - and nothing tells how long the other number is
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => 500, 'category' => 'solo'], $this->browser);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();
        self::assertGreaterThan(0, $crawler->filter('tr.lb-row .social-compact')->count());
        self::assertCount(0, $crawler->filter('tr.lb-row .rx-clap'));
        self::assertSame(['--times-comments-digits: 2'], $crawler->filter('tr.lb-row[style]')->extract(['style']));
    }

    private function assertEveryRowCarriesItsOwnControl(Crawler $crawler, string $viewerId): void
    {
        $rows = $crawler->filter('tr.lb-row:not(.times-row-relax)');
        self::assertGreaterThan(0, $rows->count(), 'No rows - no test.');

        $rows->each(static function (Crawler $row) use ($viewerId): void {
            $timeId = self::linkedTimeOf($row);
            $controls = $row->filter('.social-compact');

            if (str_contains((string) $row->attr('class'), 'is-own') || str_contains($row->html(), $viewerId)) {
                // The viewer's own row: counts only, nothing at 0
                self::assertCount(0, $row->filter('button.rx-clap'));

                return;
            }

            self::assertCount(1, $controls, 'A row without the control');
            self::assertSame('sc-lb-' . $timeId, $controls->attr('id'), 'A row carries another result\'s control');
            self::assertCount(1, $controls->children('[data-live-ignore]'));
            self::assertCount(1, $controls->filter('.rx-' . $timeId . '.rx-sheet button.rx-clap'));
        });
    }

    private static function linkedTimeOf(Crawler $row): string
    {
        self::assertSame(1, preg_match('~/result/([0-9a-f-]{36})~', (string) $row->filter('a.lb-detail-link')->attr('href'), $match));

        return $match[1];
    }
}
