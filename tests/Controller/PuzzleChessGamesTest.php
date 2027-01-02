<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Kept games of puzzle chess (docs/features/puzzle-chess.md "Our games"): the list, one game, and what its people do with it
 */
final class PuzzleChessGamesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string ME = PlayerFixture::PLAYER_REGULAR;
    private const string TOM = PlayerFixture::PLAYER_WITH_FAVORITES;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testOnlyWhoPlayedFindsIt(): void
    {
        $browser = $this->browser();
        $game = $this->game([self::ME], [self::TOM]);
        $addresses = ['GET' => ['', '/' . $game, '/' . $game . '/puzzle'], 'POST' => ['/' . $game . '/delete', '/' . $game . '/remove', '/' . $game . '/solved', '/' . $game . '/puzzle']];
        $statuses = function () use ($browser, $addresses): array {
            $statuses = [];

            foreach ($addresses as $method => $paths) {
                foreach ($paths as $path) {
                    $browser->request($method, '/en/puzzle-chess/games' . $path, ['_token' => 'csrf-token']);
                    $statuses[] = $browser->getResponse()->getStatusCode();
                }
            }

            return $statuses;
        };

        // Signed out: to the sign-in, whether there is such a game or not
        self::assertSame([302, 302, 302, 302, 302, 302, 302], $statuses());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([$game, Uuid::uuid7()->toString()] as $id) {
            $browser->request('GET', '/en/puzzle-chess/games/' . $id);
            self::assertResponseStatusCodeSame(404);
            self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $browser->getCrawler()->text());
        }

        // Switched off, there is no such address for anybody
        $off = $this->browser('admins');

        foreach ([null, self::ME] as $player) {
            if ($player !== null) {
                TestingLogin::asPlayer($off, $player);
            }

            foreach ($addresses as $method => $paths) {
                foreach ($paths as $path) {
                    $off->request($method, '/en/puzzle-chess/games' . $path, ['_token' => 'csrf-token']);
                    self::assertResponseStatusCodeSame(404, $method . $path . ' ' . $player);
                }
            }
        }
    }

    public function testTheListCountsOneAgainstOneWithSomebodyKnown(): void
    {
        $browser = $this->browser(player: self::ME);
        self::assertStringContainsString('No games yet', $this->page($browser)->text());

        // Amber wins these. A typed name and a team have no score
        $this->game([self::ME], [self::TOM]);
        $this->game([self::ME], [self::TOM]);
        $this->game([self::TOM], [self::ME]);
        $this->game([self::ME], [['name' => 'Grandma']]);
        $this->game([self::ME, ['name' => 'Ann']], [self::TOM]);

        $page = $this->page($browser);
        self::assertSame(['You and ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' 1 : 2'], $page->filter('[data-testid="puzzle-chess-scores"] li')->each(static fn (Crawler $row): string => $row->text()));
        $results = $page->filter('.chess-kept-name')->each(static fn (Crawler $row): string => $row->text());
        self::assertCount(5, $results);
        self::assertContains('You win by 0:25', $results);
        self::assertContains('Grandma wins by 0:25', $results);
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        TestingLogin::asPlayer($browser, self::TOM);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' 2 : 1', $this->page($browser)->filter('[data-testid="puzzle-chess-scores"]')->text());
    }

    public function testTheListComesInStepsAndTheScoreCountsThemAll(): void
    {
        $browser = $this->browser(player: self::ME);

        for ($i = 0; $i <= GetPuzzleChessGames::PAGE; $i++) {
            $this->game([self::ME], [self::TOM]);
        }

        $page = $this->page($browser);
        self::assertCount(GetPuzzleChessGames::PAGE, $page->filter('a.chess-kept-row'));
        self::assertStringContainsString('0 : ' . (GetPuzzleChessGames::PAGE + 1), $page->filter('[data-testid="puzzle-chess-scores"]')->text());

        $more = $page->filter('.show-more a');
        $browser->request('GET', (string) $more->attr('href'), server: ['HTTP_TURBO_FRAME' => (string) $more->attr('data-turbo-frame')]);
        $rows = $browser->getCrawler();
        self::assertCount(1, $rows->filter('turbo-frame#' . $more->attr('data-turbo-frame') . ' a.chess-kept-row'));
        self::assertCount(0, $rows->filter('.show-more, .chess-kept'));
    }

    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $other
     */
    #[DataProvider('provideWhatDeletingMeans')]
    public function testTheQuestionSaysWhatIsGone(array $other, bool $isSolved, string $question): void
    {
        $browser = $this->browser(player: self::ME);
        $url = '/' . $this->game([self::ME], $other, PuzzleFixture::PUZZLE_500_01);

        if ($isSolved) {
            $browser->submit($this->page($browser, $url)->selectButton('Add the puzzle to our solved ones')->form());
        }

        self::assertSame($question, $this->page($browser, $url)->filter('.chess-kept-out')->attr('data-turbo-confirm'));
    }

    /**
     * @return iterable<string, array{list<string|array{name: string}>, bool, string}>
     */
    public static function provideWhatDeletingMeans(): iterable
    {
        yield 'somebody else has it too' => [[self::TOM], false, 'Delete this game? It is gone for everybody who played.'];
        yield 'nobody else has it' => [[['name' => 'Tom']], false, 'Delete this game? It cannot be brought back.'];
        yield 'with a solved puzzle' => [[['name' => 'Tom']], true, 'Delete this game? It cannot be brought back. The solved puzzle stays.'];
    }

    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $other
     */
    #[DataProvider('provideWhoSeesIt')]
    public function testThePageSaysWhoSeesIt(array $other, string $sentence, string $row): void
    {
        $browser = $this->browser(player: self::ME);
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer($this->database());
        $page = $this->page($browser, '/' . $this->game([self::ME], $other));

        self::assertSame($sentence, $page->filter('.chess-kept-note')->first()->text());
        self::assertSame(['You', $row], $page->filter('.chess-kept-sides dt')->each(static fn (Crawler $side): string => $side->text()));
        self::assertSame(['1:05', '0:40'], $page->filter('.chess-kept-sides dd')->each(static fn (Crawler $side): string => $side->text()));
    }

    /**
     * @return iterable<string, array{list<string|array{name: string}>, string, string}>
     */
    public static function provideWhoSeesIt(): iterable
    {
        yield 'an account' => [[self::TOM], 'Only you and ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' see it.', PlayerFixture::PLAYER_WITH_FAVORITES_NAME];
        yield 'a typed name' => [[['name' => 'Tom']], 'Only you see it.', 'Tom'];
        // Nothing says whether it is somebody with an account
        yield 'a private player' => [[PlayerFixture::PLAYER_PRIVATE], 'Only the people who played see it.', 'Another puzzler'];
        yield 'nobody written down' => [[], 'Only the people who played see it.', 'Another puzzler'];
        // A name stays as it was written, and in the middle of a line there is no capital
        yield 'a small name first' => [[['name' => 'tom'], PlayerFixture::PLAYER_PRIVATE], 'Only the people who played see it.', 'tom + another puzzler'];
    }

    #[DataProvider('provideWhoWinsWithoutAName')]
    public function testAResultBeginsWithACapital(string $language, string $heading): void
    {
        $browser = $this->browser(player: self::ME);
        $this->database()->executeStatement('UPDATE player SET locale = ? WHERE id = ?', [$language, self::ME]);
        $browser->request('GET', self::getContainer()->get(UrlGeneratorInterface::class)->generate('puzzle_chess_kept_game', ['_locale' => $language, 'gameId' => $this->game([self::ME], [])]));

        self::assertSame($heading, $browser->getCrawler()->filter('h1')->text());
    }

    public function testANameInTheResultReadsAsItWasTyped(): void
    {
        $browser = $this->browser(player: self::ME);
        $page = $this->page($browser, '/' . $this->game([self::ME], [['name' => "O'Brien & Co"]]));

        self::assertSame("O'Brien & Co wins by 0:25", $page->filter('h1')->text());
        self::assertSame("O'Brien & Co wins by 0:25", $this->page($browser)->filter('.chess-kept-name')->first()->text());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWhoWinsWithoutAName(): iterable
    {
        yield 'en' => ['en', 'Another puzzler wins by 0:25'];
        yield 'cs' => ['cs', 'Další puzzlař vyhrává o 0:25'];
        yield 'de' => ['de', "Jemand anderes gewinnt mit\u{a0}0:25\u{a0}Vorsprung"];
        yield 'es' => ['es', 'Otra persona gana por 0:25'];
        yield 'fr' => ['fr', "Quelqu'un d'autre gagne avec 0:25 d'avance"];
        yield 'ja' => ['ja', 'ほかのパズラーが0:25差で勝ち'];
    }

    public function testFromTheSavedGameToTheSolvedPuzzle(): void
    {
        $browser = $this->browser(player: self::ME);
        $url = '/' . $this->game([self::ME], [self::TOM]);
        $page = $this->page($browser, $url . '?saved=1');
        self::assertStringContainsString('The game is saved', $page->filter('.chess-kept-done')->text());

        $which = $browser->click($page->selectLink('Which puzzle was it?')->link());
        $form = $which->filter('[data-testid="puzzle-chess-which-puzzle"] form[data-turbo-action="replace"]')->form();
        $browser->submit($form, ['puzzle' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose the puzzle first.', $browser->getCrawler()->filter('[role="alert"]')->text());

        $browser->submit($form, ['puzzle' => PuzzleFixture::PUZZLE_500_01]);
        // The very address below it: the apps go back to that one only, any other lies over it and Back shows the game again
        self::assertResponseRedirects('/en/puzzle-chess/games' . $url . '?saved=1', 303);
        $page = $browser->followRedirect();
        self::assertCount(0, $page->filter('.chess-kept-done'), 'The game is saved: said once');
        self::assertSame("500\u{a0}pieces", $page->filter('.chess-kept-puzzle .puzzle-row-meta span')->last()->text(normalizeWhitespace: false));

        // It has its puzzle now, and keeps it
        $browser->request('GET', '/en/puzzle-chess/games' . $url . '/puzzle');
        self::assertResponseRedirects('/en/puzzle-chess/games' . $url);
        $browser->request('POST', '/en/puzzle-chess/games' . $url . '/puzzle', [...$form->getPhpValues(), 'puzzle' => PuzzleFixture::PUZZLE_500_02]);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $this->database()->fetchOne('SELECT puzzle_id FROM puzzle_chess_game WHERE id = ?', [trim($url, '/')]));

        self::assertCount(2, $page->filter('.chess-kept form[data-turbo-action="replace"]'));
        self::assertCount(2, $page->filter('.chess-kept form'));
        $browser->submit($page->selectButton('Add the puzzle to our solved ones')->form());
        self::assertResponseRedirects('/en/puzzle-chess/games' . $url . '?saved=1', 303);
        $page = $browser->followRedirect();
        self::assertSame('In your solved puzzles, and in ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME . "'s", $page->filter('.chess-kept-done')->last()->text());
        self::assertCount(0, $page->selectButton('Add the puzzle to our solved ones'));
        self::assertCount(1, $page->filter('.chess-kept-note:contains("Without a time")'));
    }

    public function testNobodyToWriteDownMeansNoButton(): void
    {
        $browser = $this->browser(player: self::ME);

        // The last one: the handler would take the comma and the "#" away, and nothing is left
        foreach ([[[], 0], [[['name' => 'Tom']], 1], [[['name' => '#,']], 0]] as [$other, $buttons]) {
            $page = $this->page($browser, '/' . $this->game([self::ME], $other, PuzzleFixture::PUZZLE_500_01));
            self::assertCount($buttons, $page->selectButton('Add the puzzle to our solved ones'), json_encode($other, JSON_THROW_ON_ERROR));
        }
    }

    public function testASecretPuzzleIsNeitherNamedNorAskedFor(): void
    {
        $browser = $this->browser(player: self::ME);
        $game = $this->game([self::ME], [self::TOM], PuzzleFixture::PUZZLE_500_01);
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = ?, approved = false WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), PuzzleFixture::PUZZLE_500_01]);

        $page = $this->page($browser, '/' . $game);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_01, $page->filter('.chess-kept')->html());
        self::assertCount(0, $page->filter('.chess-kept .btn-primary'));

        $other = $this->game([self::ME], [self::TOM]);
        $token = $this->page($browser, '/' . $other . '/puzzle')->filter('.chess-kept [name="_token"]')->attr('value');
        $browser->request('POST', '/en/puzzle-chess/games/' . $other . '/puzzle', ['_token' => $token, 'puzzle' => PuzzleFixture::PUZZLE_500_01]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testWhoKeptItDeletesItAndTheOtherOneLeaves(): void
    {
        $browser = $this->browser(player: self::TOM);
        $game = $this->game([self::ME], [self::TOM]);
        $browser->submit($this->page($browser, '/' . $game)->selectButton('Remove from my games')->form());
        self::assertResponseRedirects('/en/puzzle-chess/games', 303);
        self::assertStringContainsString('The game is no longer in your games.', $browser->followRedirect()->text());
        self::assertStringContainsString('No games yet', $this->page($browser)->text());

        TestingLogin::asPlayer($browser, self::ME);
        $page = $this->page($browser, '/' . $game);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $page->filter('.chess-kept-sides')->text());
        $form = $page->selectButton('Delete this game')->form();

        $browser->request('POST', $form->getUri(), ['_token' => 'wrong']);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_chess_game WHERE id = ?', [$game]));
        $browser->submit($form);
        self::assertResponseRedirects('/en/puzzle-chess/games', 303);
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_chess_game WHERE id = ?', [$game]));
    }

    private function page(KernelBrowser $browser, string $path = ''): Crawler
    {
        $page = $browser->request('GET', '/en/puzzle-chess/games' . $path);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $blue
     * @param list<string|array{playerId?: null|string, name?: string}> $amber
     */
    private function game(array $blue, array $amber, null|string $puzzleId = null): string
    {
        return PuzzleChessGameSeeding::kept(self::getContainer()->get(MessageBusInterface::class), PlayerFixture::PLAYER_REGULAR_USER_ID, $blue, $amber, $puzzleId);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function browser(string $setting = 'everybody', null|string $player = null): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', $setting);
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        return $browser;
    }
}
