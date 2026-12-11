<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The full Times board's added rows (LadderRowsController): the window on screen comes from the page as plain numbers,
 * so whatever arrives instead must end in a 4xx or in the board's own rules - never a 500, never more than 50 rows.
 * The happy paths are in LadderTableWindowTest.
 */
final class LadderRowsControllerTest extends WebTestCase
{
    use LeaderboardSeeding;

    private const string STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function provideBadInput(): iterable
    {
        yield 'limit not a number' => [['step' => 'more', 'limit' => 'abc', 'total' => '60'], 400];
        yield 'total not a number' => [['step' => 'more', 'limit' => '25', 'total' => '6e1'], 400];
        yield 'below an array' => [['step' => 'more', 'limit' => '25', 'total' => '60', 'below' => ['2']], 400];
        yield 'step an array' => [['step' => ['more'], 'limit' => '25', 'total' => '60'], 400];
        yield 'country an array' => [['step' => 'more', 'limit' => '25', 'total' => '60', 'country' => ['cz']], 400];
        yield 'unknown step' => [['step' => 'all', 'limit' => '25', 'total' => '60'], 404];
        yield 'no step' => [['limit' => '25', 'total' => '60'], 404];
        yield 'unknown country' => [['step' => 'more', 'limit' => '25', 'total' => '60', 'country' => 'xx'], 404];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('provideBadInput')]
    public function testBadInputIsRefused(array $query, int $status): void
    {
        $this->client->request('GET', '/en/ladder-rows/solo/500', $query, server: ['HTTP_ACCEPT' => self::STREAM]);

        self::assertResponseStatusCodeSame($status);
    }

    public function testAnUnknownTypeOrPieceCountIsNoRoute(): void
    {
        $this->client->request('GET', '/en/ladder-rows/teams/500', ['step' => 'more'], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseStatusCodeSame(404);

        // Any piece count is a board (Records), but it is a number
        $this->client->request('GET', '/en/ladder-rows/solo/many', ['step' => 'more'], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Nothing left to reveal in the window the page sent: 204, nothing to render (the board announces "No more rows")
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideNothingToReveal(): iterable
    {
        yield 'every row shown' => [['step' => 'more', 'limit' => '25', 'total' => '5']];
        yield 'no gap to open' => [['step' => 'down', 'limit' => '25', 'total' => '5']];
        yield 'no gap to open upwards' => [['step' => 'up', 'limit' => '25', 'total' => '60']];
        yield 'an empty board' => [['step' => 'more', 'limit' => '25', 'total' => '0']];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('provideNothingToReveal')]
    public function testNothingToRevealIsNoContent(array $query): void
    {
        $this->client->request('GET', '/en/ladder-rows/solo/500', $query, server: ['HTTP_ACCEPT' => self::STREAM]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A tampered window - the viewer's place out of the board or not a number, numbers far past the board - is the
     * board's own business: no 500, at most one step of rows, and only rows the viewer may see
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideTamperedWindows(): iterable
    {
        yield 'own past the board' => [['step' => 'down', 'limit' => '25', 'total' => '64', 'own' => '9999']];
        yield 'own negative' => [['step' => 'down', 'limit' => '25', 'total' => '64', 'own' => '-3']];
        yield 'own not a number' => [['step' => 'up', 'limit' => '25', 'total' => '64', 'own' => 'abc']];
        yield 'own somebody else\'s place' => [['step' => 'down', 'limit' => '5', 'total' => '64', 'own' => '40', 'above' => '2', 'below' => '2']];
        yield 'everything huge' => [['step' => 'more', 'limit' => '99999999', 'total' => '99999999', 'below' => '99999999', 'above' => '99999999']];
        yield 'a window past the board' => [['step' => 'more', 'limit' => '500', 'total' => '900']];
        yield 'a gap asked for 900 rows' => [['step' => 'down', 'limit' => '1', 'total' => '900', 'own' => '899', 'above' => '0']];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('provideTamperedWindows')]
    public function testATamperedWindowStaysWithinTheBoardsRules(array $query): void
    {
        // 60 solvers faster than every fixture time: 64 public entries (the private fixture player is never listed)
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 60, firstSeconds: 100);
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);

        $this->client->request('GET', '/en/ladder-rows/solo/500', $query, server: ['HTTP_ACCEPT' => self::STREAM]);

        $status = $this->client->getResponse()->getStatusCode();
        self::assertContains($status, [200, 204]);
        $answer = (string) $this->client->getResponse()->getContent();
        self::assertLessThanOrEqual(50, substr_count($answer, 'class="lb-rank"'));
        self::assertStringNotContainsString('Jane Smith', $answer);
    }
}
