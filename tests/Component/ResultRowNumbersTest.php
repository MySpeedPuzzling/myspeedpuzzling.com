<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * A list of results is never sorted by a number no row shows (docs/features/result-row.md "The numbers of a row"): the share
 * with the place, PPM with the time, and the best time of a row that shows a later attempt.
 */
final class ResultRowNumbersTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    /**
     * A detail does not depend on the device: phones have both in every row, whatever the list is sorted by
     */
    public function testTheShareStandsWithThePlaceAndPpmWithTheTimeOnEveryDevice(): void
    {
        $results = $this->results();
        // Ten on the board: from there on a place has a share
        $this->addPlayersToTheBoardOf(PuzzleFixture::PUZZLE_500_01, 10);

        foreach (['newest', 'worst_share', 'fastest_ppm'] as $sort) {
            $results->call('changeSortBy', ['sort' => $sort]);
            $crawler = $results->render()->crawler();

            $rows = $crawler->filter('tr.result-row-paced');
            self::assertGreaterThan(0, $rows->count());
            $rows->each(static function (Crawler $row): void {
                self::assertMatchesRegularExpression('/^\d+\.\d\d PPM$/', $row->filter('.result-row-time .result-row-pace')->text());
                self::assertCount(0, $row->filter('.result-row-pace.result-row-wide, .result-row-under.result-row-wide'));
                self::assertSame(1, substr_count($row->text(), 'PPM'), 'Not twice');
            });

            $places = $crawler->filter('tr.result-row')->reduce(static fn (Crawler $row): bool => $row->filter('.result-row-place small')->count() > 0);
            $places->each(static function (Crawler $row): void {
                self::assertSame($row->filter('.result-row-place small')->text(), $row->filter('.result-row-phone.result-row-rank .rank-share-text')->text());
                self::assertCount(2, $row->filter('.rank-share-you .rank-share-bar[aria-hidden="true"]'), 'A bar with the words on every device, in coral on the own list');
            });
        }

        $results->call('changeSortBy', ['sort' => 'worst_share']);
        self::assertMatchesRegularExpression('/^(top [\d.]+ ?%|fastest)$/', $this->rowOf($results->render()->crawler(), PuzzleFixture::PUZZLE_500_01, shares: true)->filter('.result-row-place small')->text());
    }

    public function testTheBarOfSomebodyElsesShareIsGrey(): void
    {
        $results = $this->results(viewer: PlayerFixture::PLAYER_ADMIN);
        $this->addPlayersToTheBoardOf(PuzzleFixture::PUZZLE_500_01, 10);
        $results->call('changeSortBy', ['sort' => 'worst_share']);
        $crawler = $results->render()->crawler();

        self::assertGreaterThan(0, $crawler->filter('.rank-share .rank-share-bar')->count());
        self::assertCount(0, $crawler->filter('.rank-share-you'));
    }

    public function testARowOfALaterAttemptSaysTheBestTimeAndItsPlace(): void
    {
        $results = $this->results();
        $connection = self::getContainer()->get(Connection::class);
        $attempt = $connection->fetchAssociative(
            "SELECT id, puzzle_id, seconds_to_solve FROM puzzle_solving_time WHERE player_id = :player AND puzzling_type = 'solo' AND seconds_to_solve IS NOT NULL AND suspicious = false ORDER BY finished_at DESC, id LIMIT 1",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsArray($attempt);
        self::assertIsString($attempt['puzzle_id']);

        // By the newest the last attempt leads the row, also when it is not the best
        $results->call('changeSortBy', ['sort' => 'newest']);
        // Alone on its puzzle, one attempt: nothing better to say
        $connection->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle AND id <> :id', ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => $attempt['puzzle_id'], 'id' => $attempt['id']]);
        self::assertCount(0, $this->rowOf($results->render()->crawler(), $attempt['puzzle_id'])->filter('[data-testid="best-time"]'));

        // The same puzzle again, a year earlier and in ten minutes
        $columns = array_map(strval(...), array_filter(
            $connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'puzzle_solving_time' AND is_generated = 'NEVER'"),
            is_string(...),
        ));
        $values = array_map(static fn (string $column): string => match ($column) {
            'id' => 'gen_uuid_v7()',
            'seconds_to_solve' => '600',
            'finished_at' => "finished_at - INTERVAL '1 year'",
            'first_attempt' => 'false',
            default => '"' . $column . '"',
        }, $columns);
        $connection->executeStatement('INSERT INTO puzzle_solving_time ("' . implode('", "', $columns) . '") SELECT ' . implode(', ', $values) . ' FROM puzzle_solving_time WHERE id = :id', ['id' => $attempt['id']]);

        $row = $this->rowOf($results->refresh()->render()->crawler(), $attempt['puzzle_id']);
        self::assertMatchesRegularExpression('/^best 00:10:00\x{A0}· #\d+ of \d+$/u', $row->filter('[data-testid="best-time"]')->text());
        self::assertCount(0, $row->filter('[data-testid="rank-chip"]'), 'The place is the best time\'s, never the shown one\'s');

        // From ten people on with its share: "Best top % first" sorts by it
        $this->addPlayersToTheBoardOf($attempt['puzzle_id'], 10);
        $row = $this->rowOf($results->refresh()->render()->crawler(), $attempt['puzzle_id']);
        self::assertMatchesRegularExpression('/^best 00:10:00\x{A0}· #\d+ of \d+\x{A0}· (top [\d.]+ ?%|fastest)$/u', $row->filter('[data-testid="best-time"]')->text());

        // The best one leads the row: its place has the column
        $results->call('changeSortBy', ['sort' => 'best_rank']);
        $row = $this->rowOf($results->render()->crawler(), $attempt['puzzle_id']);
        self::assertCount(0, $row->filter('[data-testid="best-time"]'));
        self::assertCount(1, $row->filter('[data-testid="rank-chip"]'));
    }

    /**
     * The number has the middle line of its cell and the small words the one below: left to the grid they go above it
     */
    public function testTheSmallWordsStandUnderTheNumber(): void
    {
        $styles = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/styles/_result-row.scss');

        self::assertMatchesRegularExpression('/\.result-row-number \{\s+display: grid;\s+grid-template-rows: 1fr auto 1fr;\s+justify-items: end;\s+> :first-child \{\s+grid-row: 2;\s+\}\s+> :not\(:first-child\) \{\s+grid-row: 3;/', $styles);
    }

    private function results(string $viewer = PlayerFixture::PLAYER_REGULAR): TestLiveComponent
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $viewer);
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR], $browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function rowOf(Crawler $crawler, string $puzzleId, bool $shares = false): Crawler
    {
        $row = $crawler->filter('tr#solved-solo-' . $puzzleId);
        self::assertCount(1, $row);

        if ($shares) {
            self::assertCount(1, $row->filter('.result-row-place small'));
        }

        return $row;
    }

    private function addPlayersToTheBoardOf(string $puzzleId, int $players): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $time = $connection->fetchOne("SELECT id FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND puzzling_type = 'solo' AND seconds_to_solve IS NOT NULL LIMIT 1", ['puzzle' => $puzzleId]);
        self::assertIsString($time);
        $copy = static function (string $table, array $changed) use ($connection): string {
            $columns = array_filter($connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = :table AND is_generated = 'NEVER'", ['table' => $table]), is_string(...));

            return 'INSERT INTO ' . $table . ' ("' . implode('", "', $columns) . '") SELECT ' . implode(', ', array_map(static fn (string $column): string => $changed[$column] ?? '"' . $column . '"', $columns)) . ' FROM ' . $table . ' WHERE id = :id';
        };

        for ($i = 0; $i < $players; $i++) {
            $player = Uuid::uuid7()->toString();
            $connection->executeStatement($copy('player', ['id' => "'" . $player . "'", 'code' => "'board" . $i . "'", 'user_id' => 'NULL', 'email' => 'NULL', 'stripe_customer_id' => 'NULL']), ['id' => PlayerFixture::PLAYER_REGULAR]);
            $connection->executeStatement($copy('puzzle_solving_time', ['id' => 'gen_uuid_v7()', 'player_id' => "'" . $player . "'", 'seconds_to_solve' => (string) (900 + $i)]), ['id' => $time]);
        }
    }
}
