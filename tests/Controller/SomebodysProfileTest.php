<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\CountEventsOfPlayer;
use SpeedPuzzling\Web\Query\GetProfileNumbers;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The body of somebody else's profile (docs/features/player-profile.md): the overview, what the visitor has in common with the
 * player, and the viewer's own time beside the player's results
 */
final class SomebodysProfileTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use ProfileSeeding;

    private const string PROFILE = '/en/player-profile/';
    private const string RESULTS = '/en/player-results/';

    private KernelBrowser $browser;
    private Connection $database;
    private string $player;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->player = $this->newPlayer('Rosa Lane');
        $this->database->executeStatement("UPDATE player SET registered_at = '2024-02-03 10:00:00' WHERE id = :id", ['id' => $this->player]);
    }

    public function testNothingSolvedIsOneSentence(): void
    {
        $page = $this->profile();

        self::assertSame('No puzzles here yet.', $this->words($page, '.profile-latest .nothing-here'));
        self::assertCount(0, $page->filter('[data-testid="profile-overview"], [data-testid="all-results"], .profile-body-more, [data-testid="profile-about"]'));
        self::assertSame([], $this->waysIn($page));
    }

    public function testTheOverviewSaysHowMuchAndSinceWhen(): void
    {
        $this->solve(3000);
        self::assertSame('1 solve·here since 2024', $this->overview(), 'No event is no part of the line');

        $this->solveWith(['Ivy Marsh'], 2400, 2);
        $this->takePartIn($this->event('Lantern Open'));
        self::assertSame('2 solves·1 event·here since 2024', $this->overview());

        // New Year in Prague, the zone of every date on the page, while the stored time is still in the old year
        $this->database->executeStatement("UPDATE player SET registered_at = '2024-12-31 23:30:00' WHERE id = :id", ['id' => $this->player]);
        self::assertStringEndsWith('here since 2025', $this->overview());
    }

    /**
     * The achievement Competitor's rule: public, held in one place, over
     */
    public function testAnEventCountsOnceItWasAPublicOneAndIsOver(): void
    {
        $events = self::getContainer()->get(CountEventsOfPlayer::class);

        foreach (
            [
            'a draft' => ['is_draft' => 'true'],
            'not approved' => ['approved_at' => 'NULL'],
            'turned down' => ['rejected_at' => "'2026-09-02 10:00:00'"],
            'online' => ['is_online' => 'true'],
            'not over yet' => ['date_from' => "'2030-01-01'", 'date_to' => "'2030-01-02'"],
            ] as $what => $changed
        ) {
            $event = $this->event($what, $changed);
            $this->takePartIn($event);
            $this->solve(3000, extra: ['competition_id' => "'{$event}'"]);
        }
        self::assertSame(0, $events->attended($this->player));

        // On the list and with two results there: one event
        $event = $this->event('Lantern Open');
        $this->takePartIn($event);
        $this->solve(3000, extra: ['competition_id' => "'{$event}'"]);
        $this->solve(3100, extra: ['competition_id' => "'{$event}'"]);
        // With a result only
        $this->solve(3200, extra: ['competition_id' => "'{$this->event('Harbour Cup')}'"]);
        self::assertSame(2, $events->attended($this->player));
        self::assertStringContainsString('2 events', $this->overview());
    }

    /**
     * How long they usually take, from the sixth time on and at the two sizes everybody knows - never the fastest one
     */
    public function testTheUsualTimeStandsAlone(): void
    {
        foreach ([3000, 2900, 2800, 2700, 2600] as $i => $seconds) {
            $this->solve($seconds, daysAgo: $i);
            $this->solve($seconds, PuzzleFixture::PUZZLE_300, daysAgo: $i);
        }
        self::assertCount(0, $this->profile()->filter('[data-testid="usual-time"]'));

        $this->solve(2500, daysAgo: 9);
        $this->solve(2500, PuzzleFixture::PUZZLE_300, daysAgo: 9);
        $page = $this->profile();
        $usual = $page->filter('[data-testid="usual-time"]');
        self::assertCount(1, $usual, 'Only 500 and 1000 pieces');
        self::assertSame('500 pieces', self::plain($usual->filter('.ns-row-label')->text()));
        self::assertSame('usually 46 min', self::plain($usual->filter('.ns-row-value')->text()));
        self::assertSame(self::RESULTS . $this->player . '?category=solo&pieces=495-505', $usual->attr('href'));
        self::assertStringNotContainsString('41:40', $this->words($page, '[data-testid="profile-overview"]'));
    }

    public function testWhatTheTwoHaveInCommonLeadsToTheComparison(): void
    {
        $this->solve(3000, daysAgo: 1);
        $this->solve(2900, daysAgo: 2);
        $this->solve(9000, PuzzleFixture::PUZZLE_1000_01, daysAgo: 3);
        self::assertCount(0, $this->profile()->filter('[data-testid="both-solved"]'), 'A guest has nothing in common yet');

        $viewer = $this->viewer();
        self::assertCount(0, $this->profile()->filter('[data-testid="both-solved"]'));

        $this->solveAs($viewer, 2800);
        $row = $this->profile()->filter('[data-testid="both-solved"]');
        self::assertSame('You both solved 1 puzzle', self::plain($row->filter('.ns-row-label')->text()));
        self::assertStringStartsWith('/en/compare?kind=solo&with=', (string) $row->attr('href'));
        $this->browser->request('GET', (string) $row->attr('href'));
        self::assertResponseIsSuccessful();
    }

    /**
     * The owner reads what they saved last, everybody else what the player solved last
     */
    public function testTheLatestAreTheLastSolved(): void
    {
        $this->solve(3000, daysAgo: 9);
        $old = $this->solve(9000, PuzzleFixture::PUZZLE_1000_01, daysAgo: 0, solvedAt: '2024-05-12 10:00:00');

        $rows = $this->profile()->filter('[data-testid="latest-results"] tr[id^="activity-"]');
        self::assertStringContainsString($old, (string) $rows->last()->attr('id'));
        self::assertStringContainsString('2024', $rows->last()->text());

        TestingLogin::asPlayer($this->browser, $this->player);
        self::assertStringContainsString($old, (string) $this->profile()->filter('tr[id^="activity-"]')->first()->attr('id'));
    }

    public function testAPairLeadsToTheirResultsAsAPair(): void
    {
        $this->solve(3000);
        self::assertSame(['way-to-calendar'], $this->waysIn($this->profile()));
        self::assertCount(0, $this->profile()->filter('[data-testid="my-months"]'), 'The months are the owner\'s');

        // The same two at two sizes are one pair
        $this->solveWith(['Ivy Marsh'], 2400, 2);
        $this->solveWith(['Ivy Marsh'], 2500, 3);
        $this->solveWith(['Theo Hill'], 2600, 4);
        $row = $this->profile()->filter('[data-testid="way-to-pairs"]');
        self::assertSame('2 pairs', self::plain($row->filter('.ns-row-value')->text()));
        self::assertSame(self::RESULTS . $this->player . '?category=duo', $row->attr('href'));
    }

    public function testOnlyATeamLeadsToTheTeams(): void
    {
        $this->solveWith(['Ivy Marsh', 'Theo Hill'], 2400, 2);

        self::assertSame(self::RESULTS . $this->player . '?category=group', $this->profile()->filter('[data-testid="way-to-pairs"]')->attr('href'));
    }

    /**
     * A private player: a stranger reads the notice, somebody let in everything but the year of the registration
     */
    public function testAPrivatePlayerKeepsTheirYear(): void
    {
        $this->solve(3000);
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => $this->player]);
        $viewer = $this->viewer();
        $this->solveAs($viewer, 2800);

        $page = $this->profile();
        self::assertCount(1, $page->filter('[data-testid="private-profile"]'));
        self::assertCount(0, $page->filter('[data-testid="profile-overview"], [data-testid="latest-results"], [data-testid="profile-about"]'));

        $this->database->executeStatement('INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')', [
            'id' => Uuid::uuid7()->toString(), 'owner' => $this->player, 'viewer' => $viewer,
        ]);
        self::assertSame('1 solve', $this->overview());
        self::assertCount(1, $this->profile()->filter('[data-testid="both-solved"]'));
    }

    /**
     * One set of numbers: "All 12 results" of the profile are Solo + Pair + Team on Results, "at 500 pieces" is Solo there with
     * that filter - results, not puzzles
     */
    public function testTheNumbersAreTheOnesInTheSwitch(): void
    {
        foreach ([3000, 2900, 2800] as $i => $seconds) {
            $this->solve($seconds, daysAgo: $i);
        }
        $this->solve(9000, PuzzleFixture::PUZZLE_1000_01, daysAgo: 4, extra: ['first_attempt' => 'true']);
        $this->solve(null, daysAgo: 5);
        $this->solveWith(['Ivy Marsh'], 2400, 6);
        $this->solveWith(['Ivy Marsh'], 2300, 7);
        $this->solveWith(['Ivy Marsh', 'Theo Hill'], 2000, 8);

        $switch = $this->switch('');
        self::assertSame(['Solo 5', 'Pair 2', 'Team 1'], $switch);
        self::assertStringStartsWith('All 8 results', $this->words($this->profile(), '[data-testid="all-results"]'));

        $numbers = self::getContainer()->get(GetProfileNumbers::class)->of($this->player);
        self::assertSame([5, 2, 1, 8], [$numbers->ofKind('solo'), $numbers->ofKind('duo'), $numbers->ofKind('group'), $numbers->all()]);

        foreach ($numbers->sizes as $size) {
            if ($size->category === 'solo') {
                self::assertSame('Solo ' . $size->results, $this->switch('?category=solo&pieces=' . $size->piecesParam())[0]);
            }
        }

        // Three attempts that were not the first are not in "First tries", a filter for members
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(['Solo 1', 'Pair 0', 'Team 0'], $this->switch('?first_try=1'));
        self::assertSame('5 results', $this->words($this->browser->request('GET', self::RESULTS . $this->player), '#solved-puzzles-count'));
    }

    /**
     * On every solo row of somebody else's results, the best time however the viewer sorts; nothing on one's own
     */
    public function testMyOwnTimeStandsInTheRowsOfTheirResults(): void
    {
        $this->solve(3000, daysAgo: 1);
        $this->solve(9000, PuzzleFixture::PUZZLE_1000_01, daysAgo: 2);
        $this->solveWith(['Ivy Marsh'], 2400, 3);
        $results = self::RESULTS . $this->player;
        self::assertCount(0, $this->browser->request('GET', $results)->filter('.result-own-time'), 'A guest has none');

        $viewer = $this->viewer();
        $this->solveAs($viewer, 2800);
        $this->solveAs($viewer, 2700);
        $page = $this->browser->request('GET', $results);
        $mine = $page->filter('tr[id^="solved-"]')->each(static fn (Crawler $row): bool => str_contains($row->text(), 'My time: 45:00') || str_contains($row->text(), 'My time: 00:45:00'));
        self::assertSame([true, false], $mine);

        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => $this->player, 'category' => 'duo'], $this->browser)->component();
        self::assertInstanceOf(PlayerSolvedPuzzles::class, $component);
        self::assertSame([], $component->getMyBestTimes(), 'A time of one is not compared with a time of two');

        TestingLogin::asPlayer($this->browser, $this->player);
        self::assertStringNotContainsString('My time', $this->browser->request('GET', $results)->filter('.result-table')->text());
    }

    private function profile(): Crawler
    {
        $page = $this->browser->request('GET', self::PROFILE . $this->player);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function overview(): string
    {
        return $this->words($this->profile(), '[data-testid="profile-overview"] .facts-line');
    }

    /**
     * @return list<string>
     */
    private function switch(string $filters): array
    {
        return $this->browser->request('GET', self::RESULTS . $this->player . $filters)->filter('[data-live-action-param="changeResultsCategory"]')->each(static fn (Crawler $tab): string => trim($tab->text()));
    }

    private function viewer(): string
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :viewer AND puzzle_id = :puzzle', ['viewer' => PlayerFixture::PLAYER_WITH_FAVORITES, 'puzzle' => PuzzleFixture::PUZZLE_500_01]);
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :viewer AND puzzle_id = :puzzle', ['viewer' => PlayerFixture::PLAYER_WITH_FAVORITES, 'puzzle' => PuzzleFixture::PUZZLE_1000_01]);

        return PlayerFixture::PLAYER_WITH_FAVORITES;
    }

    private function solveAs(string $viewer, int $seconds): void
    {
        $player = $this->player;
        $this->player = $viewer;
        $this->solve($seconds);
        $this->player = $player;
    }

    /**
     * @param array<string, string> $changed column => SQL
     */
    private function event(string $name, array $changed = []): string
    {
        $id = Uuid::uuid7()->toString();
        $columns = ['is_online' => 'false', 'is_draft' => 'false', 'approved_at' => "'2026-09-01 10:00:00'", 'date_from' => "'2026-09-05'", 'date_to' => "'2026-09-06'", ...$changed];
        $this->database->executeStatement(
            'INSERT INTO competition (id, name, slug, ' . implode(', ', array_keys($columns)) . ') VALUES (:id, :name, :id, ' . implode(', ', $columns) . ')',
            ['id' => $id, 'name' => $name],
        );

        return $id;
    }

    private function takePartIn(string $event): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, player_id, registration_status, connected_at) VALUES (:id, 'Rosa Lane', 'cz', :event, 'self_joined', :player, 'registered', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'event' => $event, 'player' => $this->player],
        );
    }
}
