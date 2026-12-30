<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * The public league surfaces cost a fixed number of statements (leagues PUB, plan "Budgets"), pinned exactly - a higher
 * number is a bug to explain, not a new number. One kernel and a cache pool a reset does not empty, as on production.
 *
 * - The head (GetLeaguePublicHead) on every request - the visibility is never cached.
 * - Cold: + LeagueReader's guest view (GetLeagueStructure, GetLeagueParticipantEntrants, OfficialEntrantsView - LeagueReaderTest
 *   pins those 3). Warm (a guest, nothing changed): the head only.
 * - Signed in: the table part for the viewer every time (+ the reader's statements, + the viewer's blocklist and allow
 *   list) and what every signed-in request loads.
 */
final class LeaguePagesQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string FRAGMENT = '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS;
    private const string JSON = '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
    private const string EMBED = '/embed/league/' . LeagueFixture::LEAGUE_PAIRS;

    public function testGuestsCostTheHeadOnlyOnceWarm(): void
    {
        $browser = $this->browser();

        // The fragment is the page's table part - the same cached render, so it is warm right after the page
        foreach ([self::PAGE => [4, 1], self::FRAGMENT => [1, 1], self::JSON => [4, 1], self::EMBED => [4, 1]] as $url => [$cold, $warm]) {
            self::assertSame($cold, $this->measure($browser, $url), 'cold ' . $url);
            self::assertSame($warm, $this->measure($browser, $url), 'warm ' . $url);
        }
    }

    public function testASignedInViewerGetsTheTablesComputedForThem(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->measure($browser, self::PAGE);

        // The ninth since 2026-12-30: their own times on the season's puzzles, for the puzzle's card
        self::assertSame(9, $this->measure($browser, self::PAGE), 'page, signed in');
        self::assertSame(7, $this->measure($browser, self::FRAGMENT), 'fragment, signed in - no navbar');
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgb_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-budget-test')));

        return $browser;
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $this->queryCount($browser);
    }
}
