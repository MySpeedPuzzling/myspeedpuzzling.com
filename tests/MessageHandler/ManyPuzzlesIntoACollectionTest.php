<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzlesToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Many puzzles added or copied at once leave exactly what adding or copying them one by one leaves: the items and their
 * order, the wishes that go, the awaited puzzles that arrived (docs/features/collections/bulk-actions.md "How long it takes").
 */
final class ManyPuzzlesIntoACollectionTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FROM = '01a00000-0000-7000-8000-000000000101';
    private const string TO = '01a00000-0000-7000-8000-000000000102';
    private const string ORDERED = '01a00000-0000-7000-8000-000000000103';
    private const string WISHES = '01a00000-0000-7000-8000-000000000104';
    private const string ORGANIZATION = '018d0042-0000-0000-0000-000000000001';

    /** On the wishlist: this one leaves it when it comes into a collection, the other stays */
    private const string WISHED = PuzzleFixture::PUZZLE_9000;
    private const string WISHED_FOR_GOOD = PuzzleFixture::PUZZLE_3000;
    private const string AWAITED = PuzzleFixture::PUZZLE_4000;
    /** On both kinds of lists that wait for a puzzle, and long arrived on one of them */
    private const string AWAITED_TWICE = PuzzleFixture::PUZZLE_5000;
    private const string PLAIN = PuzzleFixture::PUZZLE_6000;
    private const string THERE = PuzzleFixture::PUZZLE_1500_02;

    private const array NEW = [self::PLAIN, self::WISHED, self::AWAITED, self::WISHED_FOR_GOOD, self::AWAITED_TWICE];

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);

        foreach ([self::FROM => 'list', self::TO => 'owned', self::ORDERED => 'ordered', self::WISHES => 'wishlist'] as $id => $type) {
            $this->database->insert('collection', [
                'id' => $id,
                'player_id' => self::PLAYER,
                'name' => $type . ' ' . substr($id, -3),
                'visibility' => 'private',
                'created_at' => TestClock::sqlParameter(),
                'type' => $type,
            ]);
        }

        // Two of them added in the same second: a copy keeps the order they have
        $this->put(self::FROM, self::PLAIN, '2026-10-01 10:00:00', comment: 'From the attic');
        $this->put(self::FROM, self::WISHED, '2026-10-02 10:00:00');
        $this->put(self::FROM, self::AWAITED, '2026-10-03 10:00:00');
        $this->put(self::FROM, self::WISHED_FOR_GOOD, '2026-10-03 10:00:00');
        $this->put(self::FROM, self::AWAITED_TWICE, '2026-10-04 10:00:00');
        $this->put(self::FROM, self::THERE, '2026-10-05 10:00:00');
        $this->put(self::ORDERED, self::AWAITED, '2026-09-01 10:00:00');
        $this->put(self::ORDERED, self::AWAITED_TWICE, '2026-09-01 10:00:00', doneAt: '2026-09-20 10:00:00');
        $this->put(self::WISHES, self::AWAITED_TWICE, '2026-09-02 10:00:00');
    }

    /**
     * @return iterable<string, array{null|CollectionType, bool, bool}>
     */
    private static function targets(): iterable
    {
        yield 'the main collection' => [null, false, true];

        foreach (CollectionType::cases() as $type) {
            yield 'type ' . $type->value => [$type, false, $type === CollectionType::Owned];
        }

        yield 'one of an organisation' => [CollectionType::Owned, true, false];
    }

    /**
     * One kernel for all types of collections: leftBy() takes everything back.
     */
    public function testManyAtOnceIsTheSameAsOneByOne(): void
    {
        $picked = [...self::NEW, self::PLAIN];
        $source = [self::AWAITED_TWICE, self::WISHED_FOR_GOOD, self::AWAITED, self::WISHED, self::PLAIN];

        foreach (self::targets() as $name => [$type, $ofOrganization, $owned]) {
            $target = $this->target($type, $ofOrganization);

            // Added: the one picked last is on top
            $this->assertSameAsOneByOne("Added into $name", $target, $owned, array_reverse(self::NEW), $picked, $picked, static fn (array $puzzleIds): AddPuzzlesToCollection => new AddPuzzlesToCollection(self::PLAYER, $puzzleIds, $target, 'Box 7'), static fn (string $puzzleId): AddPuzzleToCollection => new AddPuzzleToCollection(self::PLAYER, $puzzleId, $target, 'Box 7'));

            // Copied or moved, in whatever order they were picked: in the order of where they come from. One is there already
            $this->database->beginTransaction();
            $this->put($target, self::THERE, '2026-08-01 10:00:00');

            foreach ([CopyPuzzlesToCollection::class => 'Copied', MovePuzzlesToCollection::class => 'Moved'] as $message => $how) {
                $this->assertSameAsOneByOne("$how into $name", $target, $owned, $source, [...$picked, self::THERE], array_reverse([...$picked, self::THERE]), static fn (array $puzzleIds): object => new $message(self::PLAYER, $puzzleIds, self::FROM, $target));
            }

            $this->database->rollBack();
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }
    }

    public function testEveryPuzzleOfABoxIsAddedLikeOnItsOwn(): void
    {
        PuzzleBoxSeeding::box($this->messageBus, [self::WISHED, self::AWAITED, self::PLAIN]);
        $inside = [self::WISHED, self::AWAITED, self::PLAIN];

        $oneByOne = $this->leftBy(function () use ($inside): void {
            foreach ($inside as $puzzleId) {
                $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, $puzzleId, null, null));
            }
        });

        self::assertSame($oneByOne, $this->leftBy(fn () => $this->messageBus->dispatch(new AddPuzzlesToCollection(self::PLAYER, $inside, null))));
    }

    public function testOneThatCanNotBeAddedStopsThemAll(): void
    {
        $this->put(self::TO, self::THERE, '2026-08-01 10:00:00');
        $before = $this->state();

        try {
            $this->messageBus->dispatch(new AddPuzzlesToCollection(self::PLAYER, [self::WISHED, self::THERE, self::AWAITED], self::TO));
            self::fail('One of them is there already');
        } catch (HandlerFailedException $refused) {
            self::assertInstanceOf(MultiscanBatchRejected::class, $refused->getPrevious());
        }

        self::assertSame($before, $this->state());
    }

    public function testASecretPuzzleStopsAnAddAndIsLeftOutOfACopy(): void
    {
        // Kept secret by a round until its reveal, long on the list the others are copied from
        $this->database->insert('competition_round_puzzle', [
            'id' => Uuid::uuid7()->toString(),
            'round_id' => CompetitionApiFixture::ROUND_FUTURE,
            'puzzle_id' => self::AWAITED,
            'hide_until_round_starts' => 'true',
            'hides_everywhere' => 'true',
            'hide_mode' => 'entirely',
        ]);
        $this->database->update('puzzle', ['hide_until' => '2027-01-01 00:00:00', 'added_by_user_id' => self::PLAYER], ['id' => self::AWAITED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $before = $this->state();

        try {
            $this->messageBus->dispatch(new AddPuzzlesToCollection(self::PLAYER, self::NEW, self::TO));
            self::fail('One of them is secret');
        } catch (PuzzleNotRevealedYet) {
        }

        self::assertSame($before, $this->state());

        $outcome = $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::PLAYER, self::NEW, self::FROM, self::TO))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(SelectedPuzzlesOutcome::class, $outcome);
        self::assertSame([4, 0, 1], [$outcome->changed, $outcome->alreadyThere, $outcome->skipped]);
        self::assertSame([self::AWAITED_TWICE, self::WISHED_FOR_GOOD, self::WISHED, self::PLAIN], $this->newestFirst($this->state(), self::TO, self::NEW));
    }

    /**
     * Every save looks at all rows loaded so far: one save per puzzle is what made 500 puzzles take 18 seconds.
     */
    public function testTheNumberOfSavesDoesNotGrowWithThePuzzles(): void
    {
        $saves = [];

        foreach (['copy', 'move', 'add'] as $action) {
            foreach ([2, count(self::NEW)] as $count) {
                // The last ones: one that is a wish for good and one that is awaited, then also the others
                $puzzleIds = [...array_slice(self::NEW, 1, $count === 2 ? 2 : null), ...($count === 2 ? [] : [self::PLAIN])];
                $saves[$action][] = $this->savesOf(match ($action) {
                    'copy' => new CopyPuzzlesToCollection(self::PLAYER, $puzzleIds, self::FROM, self::TO),
                    'move' => new MovePuzzlesToCollection(self::PLAYER, $puzzleIds, self::FROM, self::TO),
                    'add' => new AddPuzzlesToCollection(self::PLAYER, $puzzleIds, self::TO),
                });
            }
        }

        // The items, then one for each listener of the one event
        self::assertSame(['copy' => [3, 3], 'move' => [3, 3], 'add' => [3, 3]], $saves);
    }

    public function testNothingComesIntoSomebodyElsesCollection(): void
    {
        // PLAYER_WITH_STRIPE's, shared with PLAYER_REGULAR: they add one at a time (AddPuzzleToSharedCollection)
        SharedCollectionSetup::share($this->database, PlayerFixture::PLAYER_REGULAR, CollectionLevel::Manage);
        $before = $this->state();

        foreach (
            [
                new AddPuzzlesToCollection(PlayerFixture::PLAYER_REGULAR, self::NEW, SharedCollectionSetup::LIST),
                new CopyPuzzlesToCollection(PlayerFixture::PLAYER_REGULAR, self::NEW, CollectionFixture::COLLECTION_PRIVATE, SharedCollectionSetup::LIST),
            ] as $message
        ) {
            self::assertInstanceOf(CollectionNotFound::class, $this->refusalOf($message));
        }

        self::assertSame($before, $this->state());
    }

    private function refusalOf(object $message): null|\Throwable
    {
        try {
            $this->messageBus->dispatch($message);

            return null;
        } catch (\Throwable $refusal) {
            return $refusal;
        }
    }

    /**
     * @param list<string> $newestFirst the new ones as the page of the collection shows them
     * @param list<string> $oneByOne
     * @param list<string> $atOnce
     * @param Closure(list<string>): object $many
     * @param null|Closure(string): object $single
     */
    private function assertSameAsOneByOne(string $what, null|string $target, bool $owned, array $newestFirst, array $oneByOne, array $atOnce, Closure $many, null|Closure $single = null): void
    {
        $expected = $this->leftBy(function () use ($oneByOne, $many, $single): void {
            foreach ($oneByOne as $puzzleId) {
                $this->messageBus->dispatch($single === null ? $many([$puzzleId]) : $single($puzzleId));
            }
        });
        $left = $this->leftBy(fn () => $this->messageBus->dispatch($many($atOnce)));

        self::assertSame($expected, $left, $what);
        self::assertSame($newestFirst, $this->newestFirst($left, $target, self::NEW), $what);
        $this->assertGotten($owned, $left, $what);
    }

    private function savesOf(object $message): int
    {
        $listener = new class {
            public int $saves = 0;

            public function preFlush(): void
            {
                $this->saves++;
            }
        };
        $events = self::getContainer()->get(EntityManagerInterface::class)->getEventManager();
        $events->addEventListener([Events::preFlush], $listener);

        try {
            $this->leftBy(fn () => $this->messageBus->dispatch($message));
        } finally {
            $events->removeEventListener([Events::preFlush], $listener);
        }

        return $listener->saves;
    }

    /**
     * @param array{items: list<array<string, mixed>>, wishes: list<mixed>, told: mixed} $left
     */
    private function assertGotten(bool $owned, array $left, string $what): void
    {
        self::assertSame($owned === false, in_array(self::WISHED, $left['wishes'], true), $what . ': the wish leaves the wishlist when the player got it');
        self::assertContains(self::WISHED_FOR_GOOD, $left['wishes'], $what);

        $done = [];

        foreach ($left['items'] as $item) {
            if (in_array($item['collection_id'], [self::ORDERED, self::WISHES], true)) {
                $done[] = [$item['collection_id'], $item['puzzle_id'], $item['done_at']];
            }
        }

        sort($done);
        $now = $owned ? TestClock::sqlParameter() : null;
        self::assertSame([
            [self::ORDERED, self::AWAITED, $now],
            [self::ORDERED, self::AWAITED_TWICE, '2026-09-20 10:00:00'],
            [self::WISHES, self::AWAITED_TWICE, $now],
        ], array_values(array_filter($done, static fn (array $item): bool => in_array($item[1], [self::AWAITED, self::AWAITED_TWICE], true))), $what);
    }

    /**
     * @param array{items: list<array<string, mixed>>, wishes: list<mixed>, told: mixed} $left
     * @param list<string> $among
     * @return list<mixed>
     */
    private function newestFirst(array $left, null|string $collectionId, array $among): array
    {
        return array_column(
            array_filter($left['items'], static fn (array $item): bool => $item['collection_id'] === $collectionId && in_array($item['puzzle_id'], $among, true)),
            'puzzle_id',
        );
    }

    /**
     * What an action leaves behind - and then it never happened.
     *
     * @return array{items: list<array<string, mixed>>, wishes: list<mixed>, told: mixed}
     */
    private function leftBy(callable $action): array
    {
        $this->database->beginTransaction();

        try {
            $action();

            return $this->state();
        } finally {
            $this->database->rollBack();
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }
    }

    /**
     * Everything of everybody, the items in the order of a collection's page. The ids are new ones each time.
     *
     * @return array{items: list<array<string, mixed>>, wishes: list<mixed>, told: mixed}
     */
    private function state(): array
    {
        return [
            'items' => $this->database->fetchAllAssociative(<<<'SQL'
SELECT player_id, collection_id, puzzle_id, comment, added_at, open_since, done_at, done_by_result_id, added_by_id, added_by_someone_else, copies, custom_values
FROM collection_item
ORDER BY player_id, collection_id, added_at DESC, id DESC
SQL),
            'wishes' => $this->database->fetchFirstColumn('SELECT puzzle_id FROM wish_list_item WHERE player_id = :player ORDER BY puzzle_id', ['player' => self::PLAYER]),
            'told' => $this->database->fetchAssociative('SELECT (SELECT count(*) FROM notification) AS notifications, (SELECT count(*) FROM feed_event) AS feed, (SELECT count(*) FROM collection_item) AS items'),
        ];
    }

    private function target(null|CollectionType $type, bool $ofOrganization): null|string
    {
        if ($type === null) {
            return null;
        }

        $this->database->update('collection', [
            'type' => $type->value,
            'organization_id' => $ofOrganization ? self::ORGANIZATION : null,
        ], ['id' => self::TO]);

        return self::TO;
    }

    private function put(null|string $collectionId, string $puzzleId, string $addedAt, null|string $doneAt = null, null|string $comment = null): void
    {
        $this->database->insert('collection_item', [
            'id' => Uuid::uuid7()->toString(),
            'collection_id' => $collectionId,
            'player_id' => self::PLAYER,
            'puzzle_id' => $puzzleId,
            'comment' => $comment,
            'added_at' => $addedAt,
            'done_at' => $doneAt,
        ]);
    }
}
