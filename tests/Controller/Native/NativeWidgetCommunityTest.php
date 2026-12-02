<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCommunityPulse;
use SpeedPuzzling\Web\Services\Native\NativeWidgetCommunity;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' home-screen widget snapshot (docs/features/mobile-apps/widget.md): version 1 of its JSON is part of the
 * native contract, it is the same for everybody, and it names only public players nobody blocked.
 */
final class NativeWidgetCommunityTest extends WebTestCase
{
    private const string URL = '/native/widget/community_v1.json';
    private const string SAM_STEADY = '018d0031-0000-0000-0000-000000000001';
    private const string EDA_EDITION = '018d0031-0000-0000-0000-000000000002';
    private const string TOM_TWIN = '018d0021-0000-0000-0000-000000000002';
    private const string GINA_GROUP = '018d0031-0000-0000-0000-000000000003';

    public function testTheShapeOfVersionOneAndItsCaching(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('600', $response->headers->getCacheControlDirective('max-age'));
        self::assertSame('600', $response->headers->getCacheControlDirective('s-maxage'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertNull($response->headers->get('Set-Cookie'), 'A shared answer must not set cookies');

        $payload = $this->decode($browser);
        // Frozen: the apps read exactly these keys (V1-PLAN.md §5.3) - add new ones, never rename or retype these
        self::assertSame(['version', 'generatedAt', 'refreshAfterSeconds', 'last24h', 'fastest', 'latest', 'mostSolved', 'allTime'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertSame(1800, $payload['refreshAfterSeconds']);
        self::assertIsArray($payload['last24h']);
        self::assertSame(['solved', 'puzzlers', 'pieces'], array_keys($payload['last24h']));
        self::assertIsArray($payload['latest']);
        self::assertIsArray($payload['allTime']);
        self::assertSame(['solved', 'puzzlers', 'pieces', 'hours'], array_keys($payload['allTime']));

        $etag = (string) $response->getEtag();
        self::assertNotSame('', $etag);
        $browser->request('GET', self::URL, server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);
    }

    public function testTheLastDayNamesOnlyPublicPlayersNobodyBlocked(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::URL);
        $before = $this->lastDay($browser);
        $this->seed();

        $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $payload = $this->decode($browser);
        $after = $this->lastDay($browser);

        // John, Sarah, Jane (private - counted, never named), Michael (blocked - counted, never named), Sam (opted out
        // of rankings), Gina's pair (counted, its guest is nobody, never named - not solo); not the suspicious time,
        // the spreadsheet import nor the backfill
        self::assertSame(6, $after['solved'] - $before['solved']);
        self::assertSame(6, $after['puzzlers'] - $before['puzzlers']);
        self::assertSame(3000, $after['pieces'] - $before['pieces']);

        self::assertIsArray($payload['fastest']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $payload['fastest']['player']);
        self::assertSame(1900, $payload['fastest']['seconds']);
        self::assertSame(500, $payload['fastest']['pieces']);
        self::assertSame('cz', $payload['fastest']['country']);
        self::assertSame('Ravensburger', $payload['fastest']['brand']);

        self::assertIsArray($payload['latest']);
        self::assertSame(['Sam Steady', PlayerFixture::PLAYER_WITH_STRIPE_NAME, PlayerFixture::PLAYER_REGULAR_NAME], array_column($payload['latest'], 'player'));

        $body = (string) $browser->getResponse()->getContent();
        foreach (['Jane Smith', PlayerFixture::PLAYER_WITH_FAVORITES_NAME, 'Eda Edition', 'Tom Twin', 'Gina Group', 'Guest Partner'] as $hidden) {
            self::assertStringNotContainsString($hidden, $body);
        }
    }

    /**
     * The fastest names a player on every home screen: a typo, a fresh time still inside its edit window, a time with
     * an open verification case and a time far below a well-solved puzzle's record are never it
     */
    public function testTheFastestIsOnlyAPlausibleTime(): void
    {
        $browser = self::createClient();
        $this->emptyTheWindow();
        $database = self::getContainer()->get(Connection::class);

        // Puzzle 3 gets at least ten earlier solo times (outside the window); its fastest is the fixtures' 28:20
        for ($i = 0; $i < GetCommunityPulse::FASTEST_PUZZLE_MIN_TIMES; $i++) {
            $this->time(PlayerFixture::PLAYER_ADMIN, 2400 + $i * 60, 60 * 24 * 10, puzzleId: PuzzleFixture::PUZZLE_500_03);
        }

        $this->time(PlayerFixture::PLAYER_WITH_STRIPE, 200, 120); // "3:20" for 3 h 20 min: below the floor
        $this->time(PlayerFixture::PLAYER_WITH_FAVORITES, 1000, 5); // still inside its edit window
        $openCase = $this->time(self::SAM_STEADY, 1100, 120);
        $database->executeStatement(
            "INSERT INTO suspicious_time_case (id, time_id, status, origin, fingerprint, detected_at, reasons, reasons_shown)
             VALUES (:id, :time, 'pending', 'scan', 'f', " . TestClock::SQL_NOW . ", '[]', '[]')",
            ['id' => Uuid::uuid7()->toString(), 'time' => $openCase],
        );
        $this->time(self::GINA_GROUP, 1200, 120, puzzleId: PuzzleFixture::PUZZLE_500_03); // 20:00 vs the puzzle's 28:20
        $this->time(PlayerFixture::PLAYER_REGULAR, 1850, 180, puzzleId: PuzzleFixture::PUZZLE_500_01); // plausible

        $browser->request('GET', self::URL);
        $payload = $this->decode($browser);
        self::assertIsArray($payload['fastest']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $payload['fastest']['player']);
        self::assertSame(1850, $payload['fastest']['seconds']);
    }

    /**
     * When no fastest is plausible there is none, and the most solved puzzle of the day is the highlight instead
     */
    public function testWithoutAPlausibleFastestTheMostSolvedPuzzleIsTheHighlight(): void
    {
        $browser = self::createClient();
        $this->emptyTheWindow();

        $this->time(PlayerFixture::PLAYER_WITH_STRIPE, 200, 120, puzzleId: PuzzleFixture::PUZZLE_500_03);
        $this->time(PlayerFixture::PLAYER_REGULAR, 3000, 60, puzzleId: PuzzleFixture::PUZZLE_500_03);
        $this->time(PlayerFixture::PLAYER_WITH_FAVORITES, 3300, 1, puzzleId: PuzzleFixture::PUZZLE_500_03);
        $this->time(PlayerFixture::PLAYER_ADMIN, 2900, 2, puzzleId: PuzzleFixture::PUZZLE_500_01);

        $browser->request('GET', self::URL);
        $payload = $this->decode($browser);

        // Settled and plausible: only John's 50:00 - so it is the fastest; then without it, nothing is
        self::assertIsArray($payload['fastest']);
        self::assertSame(3000, $payload['fastest']['seconds']);
        self::assertSame(['puzzle' => 'Puzzle 3', 'brand' => 'Ravensburger', 'pieces' => 500, 'solves' => 3], $payload['mostSolved']);

        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE seconds_to_solve = 3000",
        );
        $browser->request('GET', self::URL);
        $payload = $this->decode($browser);
        self::assertNull($payload['fastest']);
        self::assertIsArray($payload['mostSolved']);
        self::assertSame('Puzzle 3', $payload['mostSolved']['puzzle']);
    }

    /**
     * The ETag leaves generatedAt out: the next snapshot with the same numbers and names answers a widget with 304
     */
    public function testTheEtagIgnoresWhenTheSnapshotWasMade(): void
    {
        $payload = ['version' => 1, 'generatedAt' => '2026-12-02T10:00:00+00:00', 'last24h' => ['solved' => 3]];
        $later = ['generatedAt' => '2026-12-02T10:10:00+00:00'] + $payload;
        $changed = ['last24h' => ['solved' => 4]] + $payload;

        self::assertSame(NativeWidgetCommunity::etag($payload), NativeWidgetCommunity::etag($later));
        self::assertNotSame(NativeWidgetCommunity::etag($payload), NativeWidgetCommunity::etag($changed));
    }

    /**
     * A widget tap opens this locale-free URL in the Community tab: one redirect to the live activity feed
     */
    public function testTheWidgetTapLandsOnTheActivityFeed(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/widget/open');
        self::assertResponseRedirects('/en/recent-activity');

        $browser->request('GET', '/native/widget/open', server: ['HTTP_ACCEPT_LANGUAGE' => 'cs-CZ,cs;q=0.9']);
        self::assertResponseRedirects('/nedavna-aktivita');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Nothing in it depends on who asks: a guest, the private player's allowed friend and a player who blocks somebody
     * get the same bytes - so whoever fills the shared cache leaves nothing personal in it
     */
    public function testEverybodyGetsTheSameSnapshot(): void
    {
        $browser = self::createClient();
        $this->seed();

        $browser->request('GET', self::URL);
        $guest = (string) $browser->getResponse()->getContent();

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', self::URL);
            self::assertResponseIsSuccessful();
            self::assertSame($guest, (string) $browser->getResponse()->getContent());
            // Signed in or not, the answer stays shareable and sets no cookie
            self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('public'));
            self::assertNull($browser->getResponse()->headers->get('Set-Cookie'));
        }
    }

    private function seed(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => self::SAM_STEADY]);
        // Sarah blocks Michael: the widget cannot know who looks, so Michael is named for nobody
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        $this->time(PlayerFixture::PLAYER_REGULAR, 1900, 60);
        $this->time(PlayerFixture::PLAYER_WITH_STRIPE, 2100, 10);
        $this->time(PlayerFixture::PLAYER_PRIVATE, 1500, 30);
        $this->time(PlayerFixture::PLAYER_WITH_FAVORITES, 1600, 20);
        $this->time(self::SAM_STEADY, 1700, 5);
        $this->time(PlayerFixture::PLAYER_ADMIN, 1000, 15, suspicious: true);
        $this->time(self::EDA_EDITION, 1200, 2, createdVia: 'spreadsheet_import');
        $this->time(self::TOM_TWIN, 1300, 3, finishedDaysAgo: 5);

        // A pair - the fastest and the newest of all, yet never named (named rows are solo results only)
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, team)
             VALUES (:id, :player, :puzzle, 900, :tracked, :tracked, true, false, 'duo', 2, :team)",
            [
                'id' => Uuid::uuid7()->toString(),
                'player' => self::GINA_GROUP,
                'puzzle' => PuzzleFixture::PUZZLE_500_02,
                'tracked' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'),
                'team' => json_encode(['team_id' => null, 'puzzlers' => [
                    ['player_id' => self::GINA_GROUP, 'player_name' => null],
                    ['player_id' => null, 'player_name' => 'Guest Partner'],
                ]], JSON_THROW_ON_ERROR),
            ],
        );
    }

    private function time(string $playerId, int $seconds, int $minutesAgo, bool $suspicious = false, null|string $createdVia = null, int $finishedDaysAgo = 0, string $puzzleId = PuzzleFixture::PUZZLE_500_02): string
    {
        $id = Uuid::uuid7()->toString();
        $tracked = TestClock::now()->modify("-{$minutesAgo} minutes");
        $finished = $finishedDaysAgo > 0 ? $tracked->modify("-{$finishedDaysAgo} days") : $tracked;

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, suspicious, created_via)
             VALUES (:id, :player, :puzzle, :seconds, :tracked, :finished, true, false, 'solo', 1, :suspicious, :createdVia)",
            [
                'id' => $id,
                'player' => $playerId,
                'puzzle' => $puzzleId,
                'seconds' => $seconds,
                'tracked' => $tracked->format('Y-m-d H:i:s'),
                'finished' => $finished->format('Y-m-d H:i:s'),
                'suspicious' => $suspicious ? 'true' : 'false',
                'createdVia' => $createdVia,
            ],
        );

        return $id;
    }

    /**
     * Moves every result of the window out of it - the fixtures' own recent times would otherwise compete
     */
    private function emptyTheWindow(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = tracked_at - INTERVAL '3 days' WHERE tracked_at >= " . TestClock::SQL_NOW . " - INTERVAL '25 hours'",
        );
    }

    /**
     * @return array{solved: int, puzzlers: int, pieces: int}
     */
    private function lastDay(KernelBrowser $browser): array
    {
        $numbers = $this->decode($browser)['last24h'];
        self::assertIsArray($numbers);
        self::assertIsInt($numbers['solved'] ?? null);
        self::assertIsInt($numbers['puzzlers'] ?? null);
        self::assertIsInt($numbers['pieces'] ?? null);

        return ['solved' => $numbers['solved'], 'puzzlers' => $numbers['puzzlers'], 'pieces' => $numbers['pieces']];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $browser): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $payload;
    }
}
