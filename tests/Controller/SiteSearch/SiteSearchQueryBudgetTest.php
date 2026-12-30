<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The site search's answer while typing (docs/features/site-search.md) costs a fixed number of statements whatever it
 * finds - one per group, never one per row: puzzles (+ their count when the first 8 are not all), players, artists,
 * brands, the organizations directory, events; the favourites in one. Pinned exactly; the second request is counted.
 * Signed in adds what every signed-in request loads (account, profile) and, when puzzles were found, what their rows say to
 * the player: their own copies, the tick or the heart, their best times and for a member the difficulty.
 */
final class SiteSearchQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    /**
     * @return iterable<string, array{string, null|string, int}>
     */
    public static function provideRequests(): iterable
    {
        // Puzzles, players, artists, brands, organizers, events
        yield 'groups, guest' => ['/en/search/results?q=riverbend', null, 6];
        yield 'groups, player' => ['/en/search/results?q=riverbend', PlayerFixture::PLAYER_WITH_FAVORITES, 8];
        // A text finding many puzzles: their count and the boxes named like it are one statement more each
        yield 'many puzzles, guest' => ['/en/search/results?q=puzzle', null, 8];
        // Two letters find no box
        yield 'two letters, guest' => ['/en/search/results?q=pu', null, 7];
        // Signed in with puzzles found: which of them the player owns ("You own this"), solved or wishes for, and their best
        // times are one statement more each, for a member the difficulty too
        yield 'many puzzles, player' => ['/en/search/results?q=puzzle', PlayerFixture::PLAYER_REGULAR, 13];
        yield 'many puzzles, member' => ['/en/search/results?q=puzzle', PlayerFixture::PLAYER_WITH_STRIPE, 14];
        // The signed-in overhead and the favourites
        yield 'favourites (nothing typed), player' => ['/en/search/results', PlayerFixture::PLAYER_WITH_FAVORITES, 3];
    }

    #[DataProvider('provideRequests')]
    public function testTheCost(string $url, null|string $playerId, int $statements): void
    {
        $browser = self::createClient();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        self::assertSame($statements, $this->queryCount($browser), implode("\n", $this->executedSql($browser)));
    }
}
