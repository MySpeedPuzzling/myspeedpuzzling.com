<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Query\GetSearchWords;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\SearchWords;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class SearchWordsTest extends KernelTestCase
{
    public function testTheListHoldsTheWordsOfPublicPuzzlesOnly(): void
    {
        $this->rename(PuzzleFixture::PUZZLE_500_01, "quokkas\nthe spider-quokkas", "spider quokkas\nspiderquokkas");
        $this->rename(PuzzleFixture::PUZZLE_500_02, 'quokkas 1000 rb77');
        $this->rename(PuzzleFixture::PUZZLE_UNAPPROVED, 'wombatly');
        $this->rename(PuzzleFixture::PUZZLE_500_03, 'numbatly', set: "hide_until = '2999-01-01'");
        $this->rename(PuzzleFixture::PUZZLE_500_04, 'dingoly', set: "hide_image_until = '2999-01-01'");
        $this->rename(PuzzleFixture::PUZZLE_500_05, 'bilbyly', set: "hide_until = '2020-01-01', hide_image_until = '2020-01-01'");
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("INSERT INTO manufacturer (id, name, approved) VALUES ('019b0002-0000-7000-8000-0000000000a1', 'Emuly', true)");
        $connection->executeStatement("UPDATE puzzle SET manufacturer_id = '019b0002-0000-7000-8000-0000000000a1' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_03]);
        $connection->executeStatement("UPDATE artist SET name_key = 'koalaly' WHERE id = :id", ['id' => ArtistFixture::ARTIST_ONDREJ]);
        $connection->executeStatement("UPDATE artist SET other_name_keys = 'kiwily' WHERE id = :id", ['id' => ArtistFixture::ARTIST_CLARA]);
        $connection->executeStatement('INSERT INTO puzzle_artist (artist_id, puzzle_id, position) VALUES (:artist, :puzzle, 0)', ['artist' => ArtistFixture::ARTIST_ONDREJ, 'puzzle' => PuzzleFixture::PUZZLE_500_04]);
        $connection->executeStatement("UPDATE manufacturer SET name = 'Größe & Söhne' WHERE id = :id", ['id' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER]);

        $words = self::getContainer()->get(GetSearchWords::class)->all();

        // Two puzzles, although the first holds the word in several names
        self::assertSame(2, $words->puzzlesWith('quokkas'));
        self::assertSame(1, $words->puzzlesWith('spiderquokkas'));
        self::assertSame(1, $words->puzzlesWith('bilbyly'));
        self::assertGreaterThan(0, $words->puzzlesWith('grosse'));
        self::assertSame(1, $words->puzzlesWith('kiwily'));
        self::assertSame(1, $words->puzzlesWith('brushwood'));
        self::assertFalse($words->knows('rb77'));

        // A brand and an artist of a hidden puzzle only
        foreach (['wombatly', 'numbatly', 'dingoly', 'emuly', 'koalaly'] as $secret) {
            self::assertFalse($words->knows($secret), $secret);
        }
    }

    public function testNobodyWaitsForTheList(): void
    {
        $container = self::getContainer();
        $clock = new MockClock(TestClock::now());
        $afterResponse = new AfterResponse(new NullLogger());
        $searchWords = new SearchWords(new ArrayAdapter(clock: $clock), $container->get(GetSearchWords::class), $afterResponse, $clock, new NullLogger());

        // What the next request gets: whether the list knows the words, null without a list
        $request = static function () use ($searchWords, $afterResponse): null|string {
            $words = $searchWords->list();
            $afterResponse->run();

            return $words === null ? null : implode(' ', array_filter(['quokkas', 'wombatly'], $words->knows(...)));
        };

        $this->rename(PuzzleFixture::PUZZLE_500_01, 'quokkas');
        self::assertNull($request(), 'No list yet: built after the response');
        self::assertSame('quokkas', $request());

        $this->rename(PuzzleFixture::PUZZLE_500_01, 'wombatly');
        $clock->sleep(SearchWords::FRESH_SECONDS - 1);
        self::assertSame('quokkas', $request(), 'Fresh');
        self::assertSame('quokkas', $request(), 'Fresh, so nothing was built');

        $clock->sleep(1);
        self::assertSame('quokkas', $request(), 'Old: used once more, and built after the response');
        self::assertSame('wombatly', $request());
    }

    public function testAFailedBuildIsToldOnceAnHour(): void
    {
        $clock = new MockClock(TestClock::now());
        $afterResponse = new AfterResponse(new NullLogger());
        $logger = new BufferingLogger();
        // Nothing listens there
        $getSearchWords = new GetSearchWords(DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1]), $clock);
        $searchWords = new SearchWords(new ArrayAdapter(clock: $clock), $getSearchWords, $afterResponse, $clock, $logger);

        $warnings = [];

        foreach ([0, 61, SearchWords::FRESH_SECONDS, 3600] as $seconds) {
            $clock->sleep($seconds);
            self::assertNull($searchWords->list());
            $afterResponse->run();
            $warnings[] = count($logger->cleanLogs());
        }

        self::assertSame([1, 0, 0, 1], $warnings);
    }

    private function rename(string $puzzleId, string $names, null|string $loose = null, string $set = 'approved = approved'): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET search_names = :names, search_names_loose = :loose, {$set} WHERE id = :id",
            ['id' => $puzzleId, 'names' => "\n{$names}\n", 'loose' => $loose === null ? null : "\n{$loose}\n"],
        );
    }
}
