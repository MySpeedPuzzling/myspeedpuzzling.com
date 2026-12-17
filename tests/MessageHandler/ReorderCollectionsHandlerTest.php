<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ReorderCollections;
use SpeedPuzzling\Web\Query\GetExportableCollections;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPlayerCollectionsWithCounts;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\CollectionOrder;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The order of a player's collections (CollectionOrder, docs/features/collections/types-and-look.md "Library page").
 * What the pages show of it: CollectionOrderOnPagesTest.
 */
final class ReorderCollectionsHandlerTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_ADMIN;

    public function testNeverOrderedIsTheMainOneFirstThenTheNewest(): void
    {
        $old = $this->collection('2026-01-01');
        $new = $this->collection('2026-03-01');
        $middle = $this->collection('2026-02-01');

        self::assertSame([CollectionOrder::MAIN, $new, $middle, $old], $this->order());
    }

    public function testTheOrderIsKeptAndANewCollectionGoesRightUnderTheMainOne(): void
    {
        $a = $this->collection('2026-01-01');
        $b = $this->collection('2026-01-02');
        $c = $this->collection('2026-01-03');

        $this->reorder([$b, CollectionOrder::MAIN, $a, $c]);
        self::assertSame([$b, CollectionOrder::MAIN, $a, $c], $this->order());

        $d = $this->collection('2026-01-04');
        $e = $this->collection('2026-01-05');
        self::assertSame([$b, CollectionOrder::MAIN, $e, $d, $a, $c], $this->order());

        $this->reorder([$e, $c, $a, $d, $b, CollectionOrder::MAIN]);
        self::assertSame([$e, $c, $a, $d, $b, CollectionOrder::MAIN], $this->order());
    }

    /**
     * The page may be older than the collections: one created meanwhile takes the place of a new one, also when it had
     * another, and one deleted meanwhile is nothing
     */
    public function testAPageThatDoesNotKnowTheLatestCollections(): void
    {
        $a = $this->collection('2026-01-01');
        $b = $this->collection('2026-01-02');
        $created = $this->collection('2026-01-03');
        $this->reorder([$created, $a, $b, CollectionOrder::MAIN]);

        $this->reorder([$b, Uuid::uuid7()->toString(), CollectionOrder::MAIN, $a]);

        self::assertSame([$b, CollectionOrder::MAIN, $created, $a], $this->order());
    }

    public function testOnlyThePlayersOwnCollectionsMove(): void
    {
        $own = $this->collection('2026-01-01');
        $others = $this->connection()->fetchAllAssociative('SELECT id, position FROM collection WHERE player_id <> :player ORDER BY id', ['player' => self::PLAYER]);

        $this->reorder([CollectionFixture::COLLECTION_PUBLIC, $own, CollectionOrder::MAIN, CollectionFixture::COLLECTION_PRIVATE]);

        self::assertSame([$own, CollectionOrder::MAIN], $this->order());
        self::assertSame($others, $this->connection()->fetchAllAssociative('SELECT id, position FROM collection WHERE player_id <> :player ORDER BY id', ['player' => self::PLAYER]));
    }

    public function testNonsenseInTheListChangesNothingElse(): void
    {
        $a = $this->collection('2026-01-01');
        $b = $this->collection('2026-01-02');

        // Twice the same, not an id, upper case, no main one (which then stays on top)
        $this->reorder([strtoupper($a), 'not an id', $a, '', $b]);

        self::assertSame([CollectionOrder::MAIN, $a, $b], $this->order());
    }

    public function testTheNumberOfStatementsDoesNotGrowWithTheCollections(): void
    {
        $two = [$this->collection('2026-01-01'), $this->collection('2026-01-02')];
        $forTwo = $this->reorder([...$two, CollectionOrder::MAIN]);

        $sixty = $two;
        for ($i = 0; $i < 58; $i++) {
            $sixty[] = $this->collection('2026-01-03');
        }
        shuffle($sixty);
        $forSixty = $this->reorder([CollectionOrder::MAIN, ...$sixty]);

        self::assertSame([CollectionOrder::MAIN, ...$sixty], $this->order());
        self::assertCount(count($forTwo), $forSixty);
        // The lock, the player, the collections, the main one's place - and the four of the transaction and its savepoint
        self::assertCount(1, array_filter($forSixty, static fn (string $sql): bool => str_contains($sql, 'UPDATE collection')));
        self::assertCount(1, array_filter($forSixty, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE player')));
        self::assertLessThanOrEqual(8, count($forSixty), implode("\n", $forSixty));
    }

    /**
     * Every query a page, a picker, the API or the export lists them with says the same order
     *
     * @return list<string>
     */
    private function order(): array
    {
        $container = self::getContainer();
        $id = static fn (null|object $collection): string => $collection->collectionId ?? CollectionOrder::MAIN;

        $order = array_map($id, CollectionOrder::withMain($container->get(GetPlayerCollections::class)->byPlayerId(self::PLAYER)));
        self::assertSame($order, array_map($id, CollectionOrder::withMain($container->get(GetPlayerCollectionsWithCounts::class)->byPlayerId(self::PLAYER))));
        self::assertSame($order, array_map($id, CollectionOrder::withMain($container->get(GetExportableCollections::class)->byPlayerId(self::PLAYER))));

        return $order;
    }

    /**
     * @param list<string> $order
     * @return list<string> the statements it took
     */
    private function reorder(array $order): array
    {
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');
        $debugData->reset();
        self::getContainer()->get('doctrine')->getManager()->clear();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReorderCollections(self::PLAYER, $order));

        $statements = [];
        foreach ($debugData->getData() as $queries) {
            foreach (is_array($queries) ? $queries : [] as $query) {
                self::assertIsArray($query);
                self::assertIsString($query['sql']);
                $statements[] = $query['sql'];
            }
        }

        return $statements;
    }

    private function collection(string $createdAt): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection()->insert('collection', [
            'id' => $id,
            'player_id' => self::PLAYER,
            'name' => 'Collection ' . $id,
            'visibility' => 'private',
            'type' => 'owned',
            'created_at' => $createdAt,
        ]);

        return $id;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
