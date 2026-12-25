<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Applauded by Anna, Petr and 3 others" on the result detail (docs/features/home-feed/phase-3-reactions-share.md
 * "Applauded by"): the first rows of "who applauded" as the viewer sees them - "you" first, then followed, then newest,
 * two named at most; blocked players (the viewer's own blocks, one way like the list) neither named nor counted;
 * private players counted, never named; guests see the public names like the list; the viewer's applause opt-out hides
 * it. The react answer and the counts refresh bring the line back for the page to morph.
 */
final class ApplaudedByTest extends WebTestCase
{
    // PLAYER_WITH_FAVORITES's solo time - a public owner
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string VIEWER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PRIVATE_NAME = 'Jane Smith';
    private const string ADMIN_NAME = 'Admin User';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE, self::VIEWER] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . self::TIME)->reset();
        }
    }

    public function testNamesTheNewestFirstThenTheFollowedFirstAndYouFirst(): void
    {
        // Oldest first: John Doe, then Admin User
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);

        self::assertSame('Applauded by ' . self::ADMIN_NAME . ' and ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->line());

        // Somebody the viewer follows comes first
        $this->follow(self::VIEWER, [PlayerFixture::PLAYER_REGULAR]);
        self::assertSame('Applauded by ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and ' . self::ADMIN_NAME, $this->line());

        // The viewer applauds: "you" first, taking one of the two slots - the answer morphs the line in place
        $this->browser->request('POST', '/en/result/' . self::TIME . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1', 'by' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('targets=".rx-by-' . self::TIME . '"', $stream);
        self::assertStringContainsString('<span class="rx-by-names">you, ' . PlayerFixture::PLAYER_REGULAR_NAME . '</span>', $stream);
        self::assertStringContainsString(' and 1 other', $stream);
        self::assertSame('Applauded by you, ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and 1 other', $this->line());

        // A feed card's answer (no `by`) carries no line: it pays nothing for it
        $this->browser->request('POST', '/en/result/' . self::TIME . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertStringNotContainsString('rx-by', (string) $this->browser->getResponse()->getContent());

        // The counts refresh of a page showing the line brings it as markup
        $this->browser->request('GET', '/en/result-reactions/counts?by=1&ids=' . self::TIME);
        /** @var array{counts: array<string, array{by?: string}>} $counts */
        $counts = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('you, ' . PlayerFixture::PLAYER_REGULAR_NAME, $counts['counts'][self::TIME]['by'] ?? '');
        $this->browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME);
        self::assertStringNotContainsString('"by"', (string) $this->browser->getResponse()->getContent());

        // Tapping the line opens the list inline, like the count
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $link = $crawler->filter('.rx-by-' . self::TIME . ' a.rx-by-link');
        self::assertSame('rx-who-' . self::TIME, $link->attr('data-turbo-frame'));
        self::assertStringEndsWith('/en/result/' . self::TIME . '/applause', (string) $link->attr('href'));
    }

    /**
     * The apps show the list as a sheet: a name closes it and opens the profile, no player card over a sheet
     */
    public function testANameOpensThePlayerCardButNotInTheAppsSheet(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR]);
        $list = '/en/result/' . self::TIME . '/applause';

        $crawler = $this->browser->request('GET', $list);
        self::assertCount(1, $crawler->filter('body[data-controller~="players-card"] .rx-who a.players-person[data-player-card]'));

        foreach (['iPhone) MySpeedPuzzling iOS/1.3.0; Hotwire Native iOS', 'Linux; Android 15) MySpeedPuzzling Android/1.3.0; Hotwire Native Android'] as $app) {
            $crawler = $this->browser->request('GET', $list, server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (' . $app]);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('.rx-who a.players-person'), $app);
            self::assertCount(0, $crawler->filter('body[data-controller~="players-card"]'), $app);
            $crawler = $this->browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (' . $app]);
            self::assertCount(1, $crawler->filter('body[data-controller~="players-card"]'), $app);
        }
    }

    public function testOnePersonAndManyOthers(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);
        self::assertSame('Applauded by ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->line());

        $this->seedApplause([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE], minutesAgo: 30);
        // The owner of the result sees it too: their favourites first (fixture: John Doe and Admin User), the newest first
        TestingLogin::asPlayer($this->browser, self::OWNER);
        self::assertSame('Applauded by ' . self::ADMIN_NAME . ', ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and 1 other', $this->line());

        // Following nobody: Jane Smith is private but has the owner on her allow list - named to them, and the newest
        $this->follow(self::OWNER, []);
        self::assertSame('Applauded by ' . self::PRIVATE_NAME . ', ' . self::ADMIN_NAME . ' and 1 other', $this->line());
    }

    /**
     * A private applauder the viewer may not see is counted in "others", never named - no name, code or id anywhere
     * on the page; only private applauders (nobody to name) = no line, also after the viewer's own applause
     */
    public function testAPrivateApplauderIsCountedNeverNamed(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);

        self::assertSame('Applauded by ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and 1 other', $this->line());
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PRIVATE_NAME, $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $page);
        self::assertStringNotContainsStringIgnoringCase('player2', $page);

        $this->browser->request('POST', '/en/result/' . self::TIME . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1', 'by' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('you, ' . PlayerFixture::PLAYER_REGULAR_NAME, $stream);
        self::assertStringNotContainsString(self::PRIVATE_NAME, $stream);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $stream);
    }

    public function testNobodyToNameButTheViewerMeansNoLineAndNoJump(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_PRIVATE]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        $wrapper = $crawler->filter('.rx-by-' . self::TIME);
        self::assertCount(1, $wrapper, 'The wrapper the react answer morphs is missing.');
        self::assertSame('', trim($wrapper->html()));

        // Her applause adds "you" to nothing: "Applauded by you" alone says what the filled hands say - the line stays away
        $this->browser->request('POST', '/en/result/' . self::TIME . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1', 'by' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('targets=".rx-by-' . self::TIME . '"', $stream);
        self::assertStringNotContainsString('rx-by-link', $stream);
        self::assertStringNotContainsString('Applauded by', $stream);
    }

    /**
     * The viewer's own blocks (one way - "who applauded"'s rule): never named, never counted. The blocked side still
     * sees the player who blocked them, exactly as in the list - leaving them out only there would let the blocked
     * side tell (the blocked side must never be able to tell, player-blocklist.md)
     */
    public function testABlockedPlayerIsNeitherNamedNorCountedOneWayLikeTheList(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $this->block(self::VIEWER, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, self::VIEWER);

        self::assertSame('Applauded by ' . self::ADMIN_NAME, $this->line());
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $page);

        // The other way round: John Doe blocks the viewer - the list names him to her, so does the line
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer', ['viewer' => self::VIEWER]);
        $this->block(PlayerFixture::PLAYER_REGULAR, self::VIEWER);
        TestingLogin::asPlayer($this->browser, self::VIEWER);
        self::assertSame('Applauded by ' . self::ADMIN_NAME . ' and ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->line());
        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * Guests see who applauded (Jan 2026-12-11), so they see the line: the public names, a private applauder counted
     */
    public function testAGuestSeesThePublicNames(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);

        self::assertSame('Applauded by ' . self::ADMIN_NAME . ', ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and 1 other', $this->line());
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PRIVATE_NAME, $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $page);

        // The modal too (the feed opens the detail into the site modal)
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertSame('Applauded by ' . self::ADMIN_NAME . ', ' . PlayerFixture::PLAYER_REGULAR_NAME . ' and 1 other', $crawler->filter('.rx-by-' . self::TIME . ' .rx-by-link')->text());
    }

    /**
     * The viewer's "Hide applause" hides the line with the rest; an applauder who opted out is named as in the list
     * (an opt-out only hides the feature from that player - phase-4-comments.md D-optout-reach)
     */
    public function testOptOuts(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);
        self::assertSame('Applauded by ' . self::ADMIN_NAME . ' and ' . PlayerFixture::PLAYER_REGULAR_NAME, $this->line());

        $connection->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => self::VIEWER]);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, self::VIEWER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.rx-by'));
    }

    /**
     * Names are the players' own text: escaped (no |raw anywhere in the line), and a player without a name is `#CODE`
     */
    public function testNamesAreEscapedAndANamelessPlayerIsTheirCode(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET name = '<b>Bold</b> & co' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        $connection->executeStatement('UPDATE player SET name = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);

        self::assertSame('Applauded by #ADMIN and <b>Bold</b> & co', $this->line());
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('<b>Bold</b>', $page);
        self::assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; &amp; co', $page);
    }

    public function testEveryLocaleReadsAsOneLineWithTheCountKept(): void
    {
        $this->seedApplause([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE]);
        TestingLogin::asPlayer($this->browser, self::VIEWER);
        $paths = ['en' => '/en/result/', 'cs' => '/vysledek/', 'de' => '/de/ergebnis/', 'es' => '/es/resultado/', 'fr' => '/fr/resultat/', 'ja' => '/ja/結果/'];
        $expected = [
            'en' => ['Applauded by ', 'Admin User, John Doe', ' and 1 other'],
            'cs' => ['Potlesk: ', 'Admin User, John Doe', ' a 1 další'],
            'de' => ['Applaus von ', 'Admin User, John Doe', ' und 1 weiteren Person'],
            'es' => ['Aplaudido por ', 'Admin User, John Doe', ' y 1 persona más'],
            'fr' => ['Applaudi par ', 'Admin User, John Doe', ' et 1 autre'],
            'ja' => [null, 'Admin Userさん、John Doeさん', 'ほか1人が拍手しました'],
        ];

        foreach ($paths as $locale => $path) {
            $crawler = $this->browser->request('GET', $path . self::TIME);
            self::assertResponseIsSuccessful($locale);
            $link = $crawler->filter('.rx-by-' . self::TIME . ' .rx-by-link');
            [$before, $names, $after] = $expected[$locale];
            $texts = $link->filter('.rx-by-text');

            self::assertSame($names, $link->filter('.rx-by-names')->text(), $locale);
            self::assertSame($after, $texts->last()->text(normalizeWhitespace: false), $locale);
            self::assertCount($before === null ? 1 : 2, $texts, $locale);

            if ($before !== null) {
                self::assertSame($before, $texts->first()->text(normalizeWhitespace: false), $locale);
            }
        }
    }

    private function line(): string
    {
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        $line = $crawler->filter('.rx-by-' . self::TIME . ' .rx-by-link');

        return $line->count() === 0 ? '' : $line->text();
    }

    /**
     * @param list<string> $playerIds
     */
    private function follow(string $viewer, array $playerIds): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :viewer',
            ['favorites' => json_encode($playerIds), 'viewer' => $viewer],
        );
    }

    private function block(string $blocker, string $blocked): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * @param list<string> $playerIds oldest first
     */
    private function seedApplause(array $playerIds, int $minutesAgo = 60): void
    {
        foreach ($playerIds as $index => $playerId) {
            self::getContainer()->get(Connection::class)->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ' - make_interval(mins => :ago))',
                ['id' => Uuid::uuid7()->toString(), 'time' => self::TIME, 'player' => $playerId, 'ago' => $minutesAgo - $index],
            );
        }
    }
}
