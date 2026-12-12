<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use ReflectionClass;
use ReflectionProperty;
use SpeedPuzzling\Web\Entity\SearchQueryLog;
use SpeedPuzzling\Web\Message\LogSearchQuery;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SearchSurface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/search-query-log.md: what a logged search stores - and, guard, what it never can (no player, session,
 * IP or user agent: a new column or message property fails here and is a decision, not an accident).
 */
final class LogSearchQueryHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
    }

    public function testStoresTheSearchTrimmed(): void
    {
        $this->messageBus->dispatch(new LogSearchQuery('  sunset over Prague  ', SearchSurface::PuzzleSearch, 'cs', 7, true, Platform::Android));

        $row = $this->database->fetchAssociative("SELECT * FROM search_query_log WHERE query = 'sunset over Prague'");
        self::assertIsArray($row);
        self::assertSame('puzzle_search', $row['surface']);
        self::assertSame('cs', $row['locale']);
        self::assertSame(7, $row['result_count']);
        self::assertTrue($row['signed_in']);
        self::assertSame('android', $row['platform']);
        self::assertSame(TestClock::now()->format('Y-m-d H:i:s'), $row['searched_at']);
    }

    public function testCutsTheTextToTwoHundredCharactersCountingMultibyteOnes(): void
    {
        $long = str_repeat('č', 150) . str_repeat('ž', 150);

        $this->messageBus->dispatch(new LogSearchQuery($long, SearchSurface::SiteSearch, 'en', null, false, Platform::Web));

        $stored = $this->database->fetchOne("SELECT query FROM search_query_log WHERE query LIKE 'č%'");
        self::assertIsString($stored);
        self::assertSame(SearchQueryLog::MAX_QUERY_LENGTH, mb_strlen($stored));
        self::assertSame(str_repeat('č', 150) . str_repeat('ž', 50), $stored);
        self::assertNull($this->database->fetchOne("SELECT result_count FROM search_query_log WHERE query LIKE 'č%'"));
    }

    public function testAnEmptyTextWritesNothing(): void
    {
        $before = $this->rowCount();

        $this->messageBus->dispatch(new LogSearchQuery("  \t ", SearchSurface::SiteSearch, 'en', 0, false, Platform::Web));

        self::assertSame($before, $this->rowCount());
    }

    public function testNothingIdentifiesThePersonSearching(): void
    {
        /** @var list<string> $columns */
        $columns = $this->database->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_name = 'search_query_log' ORDER BY column_name",
        );
        self::assertSame(['id', 'locale', 'platform', 'query', 'result_count', 'searched_at', 'signed_in', 'surface'], $columns);

        $properties = array_map(
            static fn (ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(LogSearchQuery::class))->getProperties(),
        );
        sort($properties);
        self::assertSame(['locale', 'platform', 'query', 'resultCount', 'signedIn', 'surface'], $properties);
    }

    private function rowCount(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM search_query_log');
        self::assertIsInt($count);

        return $count;
    }
}
