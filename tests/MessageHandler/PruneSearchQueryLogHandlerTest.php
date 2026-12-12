<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\PruneSearchQueryLog;
use SpeedPuzzling\Web\MessageHandler\PruneSearchQueryLogHandler;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PruneSearchQueryLogHandlerTest extends KernelTestCase
{
    private PruneSearchQueryLogHandler $handler;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->handler = $container->get(PruneSearchQueryLogHandler::class);
        $this->database = $container->get(Connection::class);
    }

    public function testDeletesOnlySearchesPastTheRetentionOneBatchAtATime(): void
    {
        $old = [$this->insert(91), $this->insert(200)];
        $recent = [$this->insert(89), $this->insert(0)];

        self::assertSame(1, ($this->handler)(new PruneSearchQueryLog(retentionDays: 90, batchSize: 1)));
        self::assertSame(1, ($this->handler)(new PruneSearchQueryLog(retentionDays: 90, batchSize: 1000)));
        self::assertSame(0, ($this->handler)(new PruneSearchQueryLog(retentionDays: 90, batchSize: 1000)));

        foreach ($old as $id) {
            self::assertFalse($this->exists($id), 'Older than 90 days: gone');
        }

        foreach ($recent as $id) {
            self::assertTrue($this->exists($id), 'Within 90 days: kept');
        }
    }

    private function insert(int $daysAgo): string
    {
        $id = Uuid::uuid7()->toString();

        $this->database->executeStatement(
            "INSERT INTO search_query_log (id, searched_at, query, locale, surface, result_count, signed_in, platform) VALUES (:id, :at, 'prune me', 'en', 'site_search', 1, false, 'web')",
            ['id' => $id, 'at' => TestClock::now()->modify("-{$daysAgo} days")->format('Y-m-d H:i:s')],
        );

        return $id;
    }

    private function exists(string $id): bool
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM search_query_log WHERE id = :id', ['id' => $id]) > 0;
    }
}
