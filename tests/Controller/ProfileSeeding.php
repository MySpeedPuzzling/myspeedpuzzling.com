<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A player made for a test of the profile page (OwnProfileTest, SomebodysProfileTest), with the results the test needs. The
 * class has the `$player` whose results they are
 */
trait ProfileSeeding
{
    private function words(Crawler $page, string $selector): string
    {
        return trim($page->filter($selector)->text());
    }

    private static function plain(string $text): string
    {
        return trim(str_replace("\u{a0}", ' ', $text));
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
        $columns = ['suspicious' => 'false', 'unboxed' => 'false', 'first_attempt' => 'false', ...$extra];
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle_solving_time (id, seconds_to_solve, player_id, puzzle_id, tracked_at, finished_at, verified, puzzling_type, puzzlers_count, ' . implode(', ', array_keys($columns)) . ")
             VALUES (:id, :seconds, :player, :puzzle, :saved, :solved, false, 'solo', 1, " . implode(', ', $columns) . ')',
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
