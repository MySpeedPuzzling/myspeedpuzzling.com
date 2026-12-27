<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCoPuzzlers;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetProfileNumbers;
use SpeedPuzzling\Web\Query\GetProfilePeople;
use SpeedPuzzling\Web\Results\ProfileSize;
use SpeedPuzzling\Web\Results\TeamSuggestion;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The body of the own profile (docs/features/player-profile.md): its states, its numbers - each the same as on the page it
 * leads to - and the one line under the newest result
 */
final class OwnProfileTest extends WebTestCase
{
    private const string PROFILE = '/en/player-profile/';

    private KernelBrowser $browser;
    private string $player;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->player = $this->newPlayer('Rosa Lane');
    }

    public function testThePageGrowsWithTheResults(): void
    {
        $page = $this->profile();
        self::assertSame('Add a time', $this->words($page, '.profile-latest .nothing-here-button'));
        self::assertSame([], $this->waysIn($page), 'no rows and no zeros');
        self::assertCount(0, $page->filter('[data-testid="profile-times"], .profile-body-more'));
        self::assertSame('Say something about yourself', $this->words($page, '[data-testid="profile-info-add"]'));

        $this->solve(3000);
        $page = $this->profile();
        self::assertCount(1, $page->filter('.result-row'));
        self::assertSame('Add a time', $this->words($page, '.profile-latest-add a.btn-primary'));
        self::assertCount(0, $page->filter('[data-testid="all-results"], [data-testid="profile-times"], [data-testid="results-moved"]'));
        self::assertSame([], $this->waysIn($page));

        $this->solve(2900, daysAgo: 1);
        $page = $this->profile();
        self::assertCount(0, $page->filter('.profile-latest-add, [data-testid="profile-times"]'));
        self::assertSame('All 2 results', $this->words($page, '.profile-latest-all'));
        self::assertSame(['way-to-achievements', 'way-to-calendar'], $this->waysIn($page));

        // The size has its line from the third timed solve, "usually" from the sixth
        $this->solve(2800, daysAgo: 2);
        self::assertSame(['500 pieces', '46:40', '3'], $this->timesRow($this->profile(), 0));
        self::assertSame(['', 'Fastest', 'Solves'], $this->headers());

        foreach ([2700, 2600, 2500] as $i => $seconds) {
            $this->solve($seconds, daysAgo: 3 + $i);
        }

        // The median of 2500 … 3000 is 2750
        self::assertSame(['500 pieces', '46 min', '41:40', '6'], $this->timesRow($this->profile(), 0));
        self::assertSame('/en/player-results/' . $this->player . '?category=solo&pieces=495-505', $this->profile()->filter('[data-testid="profile-times"] a')->attr('href'));
        self::assertCount(0, $this->profile()->filter('.profile-times-solo'), 'Nothing but solo: no need to say it');
    }

    public function testATimeThatDoesNotCountIsCountedAsAResultAndNotTimed(): void
    {
        foreach ([3000, 3100, 3200] as $i => $seconds) {
            $this->solve($seconds, daysAgo: 1 + $i);
        }
        $this->solve(null, daysAgo: 5);
        $this->solve(60, daysAgo: 6, extra: ['suspicious' => 'true']);
        $this->solve(null, daysAgo: 7, extra: ['pieces_placed' => '300']);

        self::assertSame(['500 pieces', '50:00', '6'], $this->timesRow($this->profile(), 0));
    }

    public function testThePairsPersonReadsHowManyPuzzlesTheySolvedAndWithWhom(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->solveWith(['Ivy Marsh'], 2400 + $i, $i);
        }

        $page = $this->profile();
        self::assertSame('My puzzles', $this->words($page, '#profile-times-title'));
        self::assertSame(['500 pieces', '3 as a pair'], $this->timesRow($page, 0));
        self::assertStringContainsString('category=duo', (string) $page->filter('[data-testid="profile-times"] a')->attr('href'));
        self::assertSame('1 pair', $this->words($page, '[data-testid="way-to-pairs"] .ns-row-value'));

        $this->solveWith(['Ivy Marsh', 'Theo Hill'], 2000, 4);
        self::assertSame('1 pair, 1 team', $this->words($this->profile(), '[data-testid="way-to-pairs"] .ns-row-value'));

        // Three times of their own: those are the times, and the head says that they are the solo ones
        foreach ([3000, 3100, 3200] as $i => $seconds) {
            $this->solve($seconds, daysAgo: 10 + $i);
        }
        $page = $this->profile();
        self::assertSame(['My times', 'Solo'], [$this->words($page, '#profile-times-title'), $this->words($page, '.profile-times-solo')]);
        self::assertSame(['500 pieces', '50:00', '3'], $this->timesRow($page, 0));
    }

    /**
     * Two sizes at most: the ones timed most often, the smaller one first
     */
    public function testTheTwoSizesSolvedMostStandThere(): void
    {
        foreach ([[PuzzleFixture::PUZZLE_1000_01, 5], [PuzzleFixture::PUZZLE_500_01, 4], [PuzzleFixture::PUZZLE_300, 3]] as $size => [$puzzle, $times]) {
            for ($i = 0; $i < $times; $i++) {
                $this->solve(5000 + $i, $puzzle, daysAgo: 1 + $size * 10 + $i);
            }
        }

        $page = $this->profile();
        self::assertSame(['500 pieces', '1000 pieces'], $page->filter('[data-testid="profile-times"] tbody th')->each(static fn (Crawler $size): string => self::plain($size->text())));
    }

    /**
     * "All 168 results" and "130" lead to the results page: the same results, however they were solved
     */
    public function testTheNumbersAreThoseOfTheResults(): void
    {
        $lists = self::getContainer()->get(GetPlayerSolvedPuzzles::class);
        $all = 0;

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE] as $player) {
            $numbers = self::getContainer()->get(GetProfileNumbers::class)->of($player);
            $groups = $lists->groupByPlayerId($player);
            $solo = $lists->soloByPlayerId($player);

            self::assertSame(
                [count($solo), count($groups['duo']), count($groups['team'])],
                [$numbers->ofKind('solo'), $numbers->ofKind('duo'), $numbers->ofKind('group')],
                $player,
            );
            self::assertSame(
                count(array_filter($solo, static fn ($result): bool => $result->piecesCount >= 495 && $result->piecesCount <= 505)),
                array_sum(array_map(static fn (ProfileSize $size): int => $size->category === 'solo' && $size->pieces === 500 ? $size->results : 0, $numbers->sizes)),
                $player,
            );
            $all += $numbers->all() - $numbers->ofKind('solo');
        }

        self::assertGreaterThan(0, $all, 'No canary: nobody has a result with others');
    }

    /**
     * The rows count what their pages list, without a blocked player and without a deleted one
     */
    public function testTheRowsCountThePeopleOfTheirPages(): void
    {
        $blocked = $this->newPlayer('Blocked Person');
        $followed = $this->newPlayer('Followed Person');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', [
            'people' => json_encode([$blocked, $followed, Uuid::uuid7()->toString()], JSON_THROW_ON_ERROR),
            'id' => $this->player,
        ]);
        $this->solve(3000, daysAgo: 1);
        $this->solve(3000, PuzzleFixture::PUZZLE_1000_01, daysAgo: 2);
        $this->solveWith(['Ivy Marsh'], 2400, 3);
        $this->solveWith([$blocked], 2500, 4);
        $this->solveWith([$blocked, 'Ivy Marsh'], 2500, 5);

        foreach ([[2, 1, 2], [1, 0, 1]] as $numbers) {
            $page = $this->profile();
            $people = self::getContainer()->get(GetProfilePeople::class)->ofOwner($this->player);
            $teams = self::getContainer()->get(GetCoPuzzlers::class)->forPlayer($this->player)->teams;
            self::assertSame($numbers, [$people->pairs, $people->teams, $people->followed]);
            self::assertSame($numbers, [
                count(array_filter($teams, static fn (TeamSuggestion $team): bool => $team->size === 2)),
                count(array_filter($teams, static fn (TeamSuggestion $team): bool => $team->size > 2)),
                count(self::getContainer()->get(GetFavoritePlayers::class)->forPlayerId($this->player)),
            ], 'as many as the pages list');
            self::assertSame((string) $numbers[2], $this->words($page, '[data-testid="way-to-favorites"] .ns-row-value'));

            $connection->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self') ON CONFLICT DO NOTHING",
                ['id' => Uuid::uuid7()->toString(), 'blocker' => $this->player, 'blocked' => $blocked],
            );
        }
    }

    public function testTheNewestResultSaysOneTrueThing(): void
    {
        self::assertNull($this->fact(), 'no result');
        $this->solve(3600, daysAgo: 300);
        self::assertNull($this->fact(), 'the first one is compared with nothing');

        // The second time at a size: the puzzle again, not yet "the fastest so far"
        $this->solve(3000, daysAgo: 200);
        self::assertSame('10 min faster than your first time on it', $this->fact());

        $this->solve(3300, daysAgo: 100);
        self::assertSame('5 min faster than your first time on it', $this->fact());

        // Slower than the first and the last time: nothing, never "slower"
        $this->solve(4000, daysAgo: 90);
        self::assertNull($this->fact());

        $this->solve(3800, daysAgo: 80);
        self::assertSame('3 min faster than last time', $this->fact());

        $this->solve(2000, PuzzleFixture::PUZZLE_500_02, daysAgo: 70);
        self::assertSame('Your fastest 500 pieces so far', $this->fact());

        // Unboxed takes longer: not compared with a time of the same puzzle from the box
        $this->solve(3500, daysAgo: 60, extra: ['unboxed' => 'true']);
        self::assertNull($this->fact());

        // Nothing about a time that waits for a check, without a time, of a year, or of long ago
        $this->solve(900, daysAgo: 50, extra: ['suspicious' => 'true']);
        self::assertNull($this->fact());
        $this->solve(null, daysAgo: 49);
        self::assertNull($this->fact());
        $this->solve(1900, daysAgo: 48, extra: ['finished_at_precision' => "'year'"]);
        self::assertNull($this->fact());
    }

    public function testAPairIsComparedWithItselfOnly(): void
    {
        $this->solve(3600, daysAgo: 30);
        $this->solve(3700, daysAgo: 29);
        $this->solveWith(['Ivy Marsh'], 1800, 20);
        self::assertNull($this->fact(), 'faster than alone says nothing');

        $this->solveWith(['Ivy Marsh'], 1500, 10);
        self::assertSame('5 min faster than your first time on it', $this->fact());

        $this->solveWith(['Ivy Marsh'], 1200, 5);
        self::assertSame('Your fastest 500 pieces as this pair so far', $this->fact());

        $this->solveWith(['Theo Hill'], 1000, 4);
        self::assertNull($this->fact(), 'another pair');
    }

    public function testARoundNumberOfResultsComesFirst(): void
    {
        for ($i = 0; $i < 99; $i++) {
            $this->solve(3000 + $i, daysAgo: 200 - $i);
        }
        self::assertNull($this->fact());

        $this->solve(2000, daysAgo: 1);
        self::assertSame('Result number 100', $this->fact());
    }

    /**
     * The list goes by the day of saving: an old solve added now says both days and claims nothing
     */
    public function testAnOldSolveAddedNowSaysBothDays(): void
    {
        $this->solve(3600, daysAgo: 3);
        $this->solve(3500, daysAgo: 2);
        $this->solve(1000, daysAgo: 0, solvedAt: '2024-05-12 12:00:00');

        $page = $this->profile();
        self::assertNull($this->fact());
        $added = $this->words($page, '.result-row [data-testid="result-added-later"] .result-row-phone');
        self::assertSame('Solved on 12 May 2024', $this->words($page, '.result-row [data-testid="result-added-later"] .result-row-wide'), 'the table has a column for the day of saving');
        self::assertStringStartsWith('Added ', $added);
        self::assertStringEndsWith(', solved on 12 May 2024', $added);
        self::assertCount(1, $page->filter('[data-testid="result-added-later"]'));

        // Nobody else reads either
        self::ensureKernelShutdown();
        $visitor = self::createClient();
        $page = $visitor->request('GET', self::PROFILE . $this->player);
        self::assertCount(3, $page->filter('.result-row'));
        self::assertCount(0, $page->filter('[data-testid="result-fact"], [data-testid="result-added-later"]'));
    }

    /**
     * Never two lines under each other: one about both, for who knew both, only as long as they are news
     */
    public function testOneLineSaysWhatLeftThePage(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->solve(3000 + $i, daysAgo: 1 + $i);
        }

        $page = $this->profile();
        self::assertSame('Search and filters are on Results now', $this->words($page, '.profile-latest-moved'));

        $this->member();
        $page = $this->profile();
        self::assertSame('Search and filters are on Results, the average time is on Statistics', $this->words($page, '.profile-latest-moved'));
        self::assertSame(
            ['/en/player-results/' . $this->player, '/en/player-statistics/' . $this->player . '#how-fast'],
            $page->filter('.profile-latest-moved a')->extract(['href']),
        );
    }

    public function testTheAchievementsAreARow(): void
    {
        $this->solve(3000, daysAgo: 1);
        $this->solve(3100, daysAgo: 2);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET achievement_points = 5 WHERE id = :id', ['id' => $this->player]);

        // Earned without a membership: one grey line - no lock, no number
        $row = $this->profile()->filter('[data-testid="way-to-achievements"]');
        self::assertSame('You have earned achievements. Become a member to see them.', trim($row->filter('.ns-row-help')->text()));
        self::assertCount(0, $row->filter('img, .ns-row-value'));

        $this->member();
        self::assertCount(0, $this->profile()->filter('[data-testid="way-to-achievements"] .ns-row-help, [data-testid="way-to-achievements"] .ns-row-value'), 'none earned: the word alone');

        foreach (['streak' => 3, 'puzzles_solved' => 1, 'pieces_solved' => 2, 'team_player' => 1] as $type => $tier) {
            $this->earn($type, $tier, revealed: true);
        }
        $this->earn('speed_500_pieces', 1, revealed: false);
        $page = $this->profile();
        $row = $page->filter('[data-testid="way-to-achievements"]');
        self::assertCount(3, $row->filter('img.badge-art'));
        self::assertStringContainsString('streak-t3', (string) $row->filter('img.badge-art')->first()->attr('src'), 'the best first');
        self::assertSame('5', $this->words($page, '[data-testid="way-to-achievements"] .ns-row-value'));
        self::assertStringNotContainsString('speed_500_pieces', $page->filter('.profile-body')->html(), 'Not before its reveal');
        self::assertSame('/en/my/achievement-reveals', $page->filter('.profile-latest a[data-testid="achievements-to-reveal"]')->attr('href'));
    }

    private function profile(): Crawler
    {
        TestingLogin::asPlayer($this->browser, $this->player);
        $page = $this->browser->request('GET', self::PROFILE . $this->player);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function fact(): null|string
    {
        $page = $this->profile();
        $fact = $page->filter('[data-testid="result-fact"]');

        if ($fact->count() === 0) {
            return null;
        }

        self::assertCount(1, $page->filter('.result-row')->first()->filter('[data-testid="result-fact"]'), 'the newest one only');
        self::assertCount(1, $fact);

        return trim($fact->text());
    }

    private function words(Crawler $page, string $selector): string
    {
        return trim($page->filter($selector)->text());
    }

    /**
     * @return list<string>
     */
    private function timesRow(Crawler $page, int $row): array
    {
        return $page->filter('[data-testid="profile-times"] tbody tr')->eq($row)->filter('th, td')->each(static fn (Crawler $cell): string => self::plain($cell->text()));
    }

    private static function plain(string $text): string
    {
        return trim(str_replace("\u{a0}", ' ', $text));
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return array_map(static fn (string $name): string => $name === 'Size' ? '' : $name, $this->profile()->filter('[data-testid="profile-times"] thead th')->each(static fn (Crawler $cell): string => trim($cell->text())));
    }

    /**
     * @return list<null|string>
     */
    private function waysIn(Crawler $page): array
    {
        return $page->filter('[data-testid="profile-ways-in"] a')->each(static fn (Crawler $row): null|string => $row->attr('data-testid'));
    }

    /**
     * @param array<string, string> $extra column => SQL
     */
    private function solve(null|int $seconds, string $puzzle = PuzzleFixture::PUZZLE_500_01, int $daysAgo = 0, null|string $solvedAt = null, array $extra = []): string
    {
        $id = Uuid::uuid7()->toString();
        $saved = TestClock::now()->modify('-' . $daysAgo . ' days')->format('Y-m-d H:i:s');
        $columns = ['suspicious' => 'false', 'unboxed' => 'false', ...$extra];
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle_solving_time (id, seconds_to_solve, player_id, puzzle_id, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, ' . implode(', ', array_keys($columns)) . ")
             VALUES (:id, :seconds, :player, :puzzle, :saved, :solved, false, false, 'solo', 1, " . implode(', ', $columns) . ')',
            ['id' => $id, 'seconds' => $seconds, 'player' => $this->player, 'puzzle' => $puzzle, 'saved' => $saved, 'solved' => $solvedAt ?? $saved],
        );

        return $id;
    }

    /**
     * @param list<string> $others ids of players, or names of people without an account
     */
    private function solveWith(array $others, int $seconds, int $daysAgo): void
    {
        $id = $this->solve($seconds, daysAgo: $daysAgo);
        $keys = array_map(static fn (string $other): string => Uuid::isValid($other) ? $other : 'g:' . strtolower($other), $others);
        sort($keys);
        $connection = self::getContainer()->get(Connection::class);
        $team = $connection->fetchOne('SELECT id FROM puzzling_team WHERE composition_key = :key', ['key' => sha1($this->player . implode('|', $keys))]);

        if ($team === false) {
            $team = Uuid::uuid7()->toString();
            $connection->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, :size, ' . TestClock::SQL_NOW . ')', [
                'id' => $team, 'key' => sha1($this->player . implode('|', $keys)), 'size' => count($others) + 1,
            ]);

            foreach ([$this->player, ...$others] as $position => $member) {
                $connection->executeStatement('INSERT INTO puzzling_team_member (id, player_id, guest_name, position, team_id, member_key) VALUES (:id, :player, :guest, :position, :team, :key)', [
                    'id' => Uuid::uuid7()->toString(),
                    'player' => Uuid::isValid($member) ? $member : null,
                    'guest' => Uuid::isValid($member) ? null : $member,
                    'position' => $position,
                    'team' => $team,
                    'key' => Uuid::isValid($member) ? $member : 'g:' . strtolower($member),
                ]);
            }
        }

        $connection->executeStatement('UPDATE puzzle_solving_time SET puzzling_type = :type, puzzlers_count = :count, puzzling_team_id = :team, team = :people WHERE id = :id', [
            'type' => count($others) === 1 ? 'duo' : 'team',
            'count' => count($others) + 1,
            'team' => $team,
            'people' => json_encode(['team_id' => null, 'puzzlers' => array_map(
                static fn (string $member): array => Uuid::isValid($member) ? ['player_id' => $member, 'player_name' => null] : ['player_id' => null, 'player_name' => $member],
                [$this->player, ...$others],
            )], JSON_THROW_ON_ERROR),
            'id' => $id,
        ]);
    }

    private function member(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, :now, :until)',
            ['id' => Uuid::uuid7()->toString(), 'player' => $this->player, 'now' => TestClock::now()->format('Y-m-d H:i:s'), 'until' => TestClock::now()->modify('+1 year')->format('Y-m-d H:i:s')],
        );
    }

    private function earn(string $type, int $tier, bool $revealed): void
    {
        self::getContainer()->get(Connection::class)->insert('badge', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $this->player,
            'type' => $type,
            'tier' => $tier,
            'earned_at' => '2026-01-01 12:00:00',
            'revealed_at' => $revealed ? '2026-01-02 12:00:00' : null,
        ]);
    }

    private function newPlayer(string $name): string
    {
        $id = Uuid::uuid7()->toString();
        $code = substr(md5($name), 0, 8);
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO player (id, code, user_id, registered_at, name) VALUES (:id, :code, :user, :now, :name)',
            ['id' => $id, 'code' => $code, 'user' => 'auth0|' . $code, 'now' => TestClock::now()->format('Y-m-d H:i:s'), 'name' => $name],
        );

        return $id;
    }
}
