<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The page after a saved result (docs/features/result-page.md): complete in the first answer, the board and the month in
 * frames of their own that only the result's people get.
 */
final class ResultPageTest extends WebTestCase
{
    private const string PAGE = '/en/time-added/';

    public function testTheFirstScreenIsCompleteInTheFirstAnswerAndTheRestComesLater(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // John's third try and best time of it
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();

        self::assertSame('28:20', $crawler->filter('[data-testid="result-time"]')->text());
        self::assertSame('personal_best', $crawler->filter('h1')->attr('data-say'));
        self::assertSame('3:20 faster', $crawler->filter('[data-testid="result-faster"]')->text());
        self::assertGreaterThanOrEqual(2, $crawler->filter('[data-testid="result-facts"] li')->count());
        self::assertCount(1, $crawler->filter('[data-testid="result-share-entry"] [data-testid="result-share-open"]'));
        // Edit, and "Add your photo" while the result has none
        self::assertGreaterThanOrEqual(1, $crawler->filter('.rp-next a[href*="' . PuzzleSolvingTimeFixture::TIME_08 . '"]')->count());

        // A picture that fails is put away, and nothing waits for the old drawn square
        self::assertCount(0, $crawler->filter('img[src*="/result-image/"]'));

        foreach (['result-board' => '/board', 'result-month' => '/month'] as $frame => $path) {
            $source = $crawler->filter('turbo-frame#' . $frame)->attr('src');
            self::assertSame('/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . $path, $source);

            $part = $browser->request('GET', $source);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $part->filter('turbo-frame#' . $frame));
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }
    }

    public function testEveryKindOfResultHasItsPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // A pair: no board (it is about solo times), its people by name
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_12);
        self::assertResponseIsSuccessful();
        self::assertSame('pair', $crawler->filter('h1')->attr('data-say'));
        // Both of them - the list of a result leaves out whoever saved it; a private partner without a name or an id
        self::assertCount(2, $crawler->filter('[data-testid="result-people"] .lb-player'));
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $crawler->filter('[data-testid="result-people"]')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $crawler->filter('[data-testid="result-people"]')->html());
        self::assertStringContainsString('8.3', $crawler->filter('[data-fact="pace"]')->text(), '1000 pieces in an hour, per person');
        self::assertCount(0, $crawler->filter('#result-board'));
        self::assertCount(1, $crawler->filter('#result-month'));
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_12 . '/board');
        self::assertResponseStatusCodeSame(404);

        // No picture at all, and no time
        $this->database($browser)->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->database($browser)->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rp-picture img'));
        self::assertSame('28:20', $crawler->filter('[data-testid="result-time"]')->text());

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_46_RELAX_NO_FINISHED_AT);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="result-time"]'));
        self::assertCount(1, $crawler->filter('h1'));
    }

    public function testSomebodyElsesResultIsToldNeutrallyWithoutItsPartsAndButtons(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertSame('other', $crawler->filter('h1')->attr('data-say'));
        self::assertCount(0, $crawler->filter('turbo-frame#result-board, turbo-frame#result-month, [data-testid="result-share-entry"], [data-testid="result-faster"]'));

        foreach (['board', 'month'] as $part) {
            $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . '/' . $part);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testWhoKeepsOutOfTheRankingsGetsNoBoard(): void
    {
        $browser = self::createClient();
        $this->database($browser)->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::PAGE . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#result-board, [data-fact="place"], [data-fact="took_longer"]'));
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_08 . '/board');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheBoardNamesOnlyPeopleTheViewerFollowsAndMaySee(): void
    {
        $browser = self::createClient();
        // Follows Jane (private) and Michael, all of them with a time on the puzzle
        $this->database($browser)->executeStatement(
            'UPDATE player SET favorite_players = :people WHERE id = :id',
            ['people' => json_encode([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_FAVORITES]), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_01 . '/board');
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $crawler->filter('.rp-people-list')->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html, 'a private player is never named, not even by an id');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $html, 'nobody the viewer does not follow');
    }

    private function database(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
