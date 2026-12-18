<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMediaConsentWithdrawn;
use SpeedPuzzling\Web\Message\ChangeOnlineTimelapseConsent;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\MessageHandler\DeleteOnlineMediaOfParticipantHandler;
use SpeedPuzzling\Web\Query\GetParticipantOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaConsentWithdrawal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use SpeedPuzzling\Web\Value\OnlineMediaObjectList;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Value\PresignedUpload;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/online-competitions/media-consent-withdrawal.md: the person withdraws their consent to the evidence
 * photos of a competition entry - recorded, no new photo taken, every photo and burst of the entry deleted from object
 * storage and its row, nobody else's touched.
 */
final class DeleteOnlineMediaOfParticipantHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private FakeOnlineMediaStorage $storage;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->storage = $container->get(FakeOnlineMediaStorage::class);
    }

    public function testEveryPhotoOfTheEntryGoesAndNoNewOneIsTaken(): void
    {
        $prefix = sprintf('online/%s/%s/%s/', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $fixturePhotoKey = $prefix . OnlineRoundsFixture::MEDIA_EMPTY_MAT_CONNECTED . '.jpg';
        $this->storage->put(OnlineMediaStore::Primary, $fixturePhotoKey, 182_000);
        $burst = $this->media(OnlineMediaKind::Burst);
        $this->storage->upload($burst);
        // Its upload never arrived - the row goes all the same
        $finishPhoto = $this->media(OnlineMediaKind::Button);
        // An upload that arrived after its row was gone
        $leftover = $prefix . Uuid::uuid7()->toString() . '.jpg';
        $this->storage->put(OnlineMediaStore::Primary, $leftover, 90_000);
        // Somebody else's photo in the same round
        $otherKey = sprintf('online/%s/%s/%s/%s.jpg', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, Uuid::uuid7()->toString());
        $this->storage->put(OnlineMediaStore::Primary, $otherKey, 90_000);

        $before = self::getContainer()->get(GetParticipantOnlineMedia::class)->summary(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame(3, $before->mediaCount());
        self::assertNull($before->consentWithdrawnAt);
        self::assertSame(['burst' => 1, 'button' => 1, 'empty_mat' => 1], $before->rounds[0]->byKind);

        $result = self::getContainer()->get(OnlineMediaConsentWithdrawal::class)->withdraw(OnlineRoundsFixture::PARTICIPANT_CONNECTED);

        self::assertSame(3, $result->found);
        self::assertSame(3, $result->deleted);
        self::assertSame(0, $result->failed);
        self::assertSame(1, $result->leftoverObjectsDeleted);
        self::assertTrue($result->isComplete());

        self::assertSame(0, $this->connection->fetchOne(
            'SELECT COUNT(*) FROM online_entry_media WHERE online_entry_id = :entry',
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        ));
        $deleted = $this->storage->deleted();
        self::assertContains('primary/' . $fixturePhotoKey, $deleted);
        self::assertContains('primary/' . $burst->objectKey, $deleted);
        self::assertContains('primary/' . $finishPhoto->objectKey, $deleted);
        self::assertContains('primary/' . $leftover, $deleted);
        self::assertNotContains('primary/' . $otherKey, $deleted);

        // Recorded - the timing evidence (events) and the entry itself stay
        $this->entityManager->clear();
        $after = self::getContainer()->get(GetParticipantOnlineMedia::class)->summary(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame(TestClock::FROZEN_NOW, $after->consentWithdrawnAt?->format('Y-m-d H:i:s'));
        self::assertSame(0, $after->mediaCount());
        self::assertGreaterThan(0, $this->connection->fetchOne(
            'SELECT COUNT(*) FROM online_entry_event WHERE online_entry_id = :entry',
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        ));

        // The phone's next photo is refused (the outbox drops it)
        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterOnlineMedia(
                mediaId: Uuid::uuid7()->toString(),
                participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED,
                roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
                deviceId: 'phone-a',
                kind: OnlineMediaKind::Periodic,
                takenMs: 1_792_002_832_345,
                bytes: 50_000,
                contentType: 'image/jpeg',
            ));
            self::fail('A photo of a withdrawn consent was taken');
        } catch (OnlineMediaConsentWithdrawn) {
        }

        // Again: nothing left, the first moment stays
        $again = self::getContainer()->get(OnlineMediaConsentWithdrawal::class)->withdraw(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame(0, $again->found);
        self::assertTrue($again->isComplete());
    }

    /**
     * "Make my time-lapse" switched off (venue.md §5): the time-lapse pictures taken so far go after the commit - the
     * evidence stays, and so does every object that is not a time-lapse's
     */
    public function testSwitchingTheTimelapseOffDeletesItsPicturesOnly(): void
    {
        $prefix = sprintf('online/%s/%s/%s/', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $chunk = $this->media(OnlineMediaKind::TimelapseChunk);
        $this->storage->upload($chunk);
        $periodic = $this->media(OnlineMediaKind::Periodic);
        $this->storage->upload($periodic);
        $leftoverChunk = $prefix . Uuid::uuid7()->toString() . '.mjpeg';
        $this->storage->put(OnlineMediaStore::Primary, $leftoverChunk, 2_000_000);
        $leftoverPhoto = $prefix . Uuid::uuid7()->toString() . '.jpg';
        $this->storage->put(OnlineMediaStore::Primary, $leftoverPhoto, 90_000);
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $bus->dispatch(new ChangeOnlineTimelapseConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED, true));
        self::assertSame([], $this->storage->deleted(), 'switching it on deletes nothing');

        $bus->dispatch(new ChangeOnlineTimelapseConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED, false));

        self::assertEqualsCanonicalizing(['primary/' . $chunk->objectKey, 'primary/' . $leftoverChunk], $this->storage->deleted());
        self::assertNotContains($chunk->id->toString(), $this->mediaIdsLeft());
        self::assertContains($periodic->id->toString(), $this->mediaIdsLeft());
        self::assertContains(OnlineRoundsFixture::MEDIA_EMPTY_MAT_CONNECTED, $this->mediaIdsLeft());

        // Off again: nothing to find, no store asked
        $result = $this->handler(self::refusing([], throws: true), new InMemoryLogger())(new DeleteOnlineMediaOfParticipant(OnlineRoundsFixture::PARTICIPANT_CONNECTED, timelapseOnly: true));
        self::assertSame(0, $result->found);
        self::assertSame(0, $result->leftoverObjectsDeleted);
    }

    public function testAnObjectTheStoreKeepsKeepsItsRow(): void
    {
        $stuck = $this->media(OnlineMediaKind::Periodic);
        $logger = new InMemoryLogger();

        $result = $this->handler(self::refusing([$stuck->objectKey]), $logger)(new DeleteOnlineMediaOfParticipant(OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        self::assertSame(2, $result->found);
        self::assertSame(1, $result->deleted);
        self::assertSame(1, $result->failed);
        self::assertFalse($result->isComplete());
        self::assertSame([$stuck->id->toString()], $this->mediaIdsLeft());
        self::assertTrue($logger->hasRecord('warning', 'their rows stay, ask again'));
    }

    public function testAStoreThatFailsKeepsEveryRow(): void
    {
        $this->media(OnlineMediaKind::Periodic);
        $logger = new InMemoryLogger();

        $result = $this->handler(self::refusing([], throws: true), $logger)(new DeleteOnlineMediaOfParticipant(OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        self::assertSame(0, $result->deleted);
        self::assertSame(2, $result->failed);
        self::assertCount(2, $this->mediaIdsLeft());
        self::assertTrue($logger->hasRecord('warning', 'the rows stay, ask again'));
    }

    /**
     * Rows of a store that is not configured (the second one, the own bucket) stay - never deleted blindly - and the
     * deletion is incomplete and an error (Sentry): a withdrawal or an account deletion that cannot finish (venue.md §6)
     */
    public function testARowOfAStoreThatIsNotConfiguredIsSkippedLoudly(): void
    {
        $secondary = $this->media(OnlineMediaKind::Burst, OnlineMediaStore::Secondary);
        $ownBucket = $this->media(OnlineMediaKind::TimelapseChunk, OnlineMediaStore::Dedicated);
        $logger = new InMemoryLogger();

        $result = $this->handler($this->storage, $logger)(new DeleteOnlineMediaOfParticipant(OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        self::assertSame(1, $result->deleted);
        self::assertSame(2, $result->skipped);
        self::assertFalse($result->isComplete());
        self::assertFalse($result->toArray()['complete']);
        self::assertEqualsCanonicalizing([$secondary->id->toString(), $ownBucket->id->toString()], $this->mediaIdsLeft());
        self::assertTrue($logger->hasRecord('error', 'store that is not configured'));
    }

    public function testOnlyAParticipantOfTheCompetitionNamed(): void
    {
        $this->expectException(CompetitionParticipantNotFound::class);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new WithdrawOnlineMediaConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, CompetitionParticipantFixture::PARTICIPANT_SELF_JOINED),
        );
    }

    /**
     * @return list<string>
     */
    private function mediaIdsLeft(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM online_entry_media WHERE online_entry_id = :entry ORDER BY id',
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        );

        return $ids;
    }

    private function media(OnlineMediaKind $kind, OnlineMediaStore $store = OnlineMediaStore::Primary): OnlineEntryMedia
    {
        $onlineEntry = $this->entityManager->find(OnlineEntry::class, OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED);
        self::assertNotNull($onlineEntry);

        $id = Uuid::uuid7();
        $media = new OnlineEntryMedia(
            id: $id,
            onlineEntry: $onlineEntry,
            kind: $kind,
            takenMs: 1_792_002_832_345,
            store: $store,
            objectKey: sprintf('online/%s/%s/%s/%s.%s', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $id->toString(), match ($kind) {
                OnlineMediaKind::Burst => 'bin',
                OnlineMediaKind::TimelapseChunk => 'mjpeg',
                default => 'jpg',
            }),
            contentType: $kind === OnlineMediaKind::Burst || $kind === OnlineMediaKind::TimelapseChunk ? 'application/octet-stream' : 'image/jpeg',
            declaredBytes: 35_000,
            createdAt: TestClock::now(),
        );
        $this->entityManager->persist($media);
        $this->entityManager->flush();

        return $media;
    }

    private function handler(OnlineMediaStorage $storage, InMemoryLogger $logger): DeleteOnlineMediaOfParticipantHandler
    {
        $container = self::getContainer();

        return new DeleteOnlineMediaOfParticipantHandler(
            $container->get(GetParticipantOnlineMedia::class),
            $storage,
            $container->get(OnlineMediaStores::class),
            $container->get(MessageBusInterface::class),
            $logger,
        );
    }

    /**
     * A store refusing to delete these keys - or failing every request
     *
     * @param list<string> $keys
     */
    private static function refusing(array $keys, bool $throws = false): OnlineMediaStorage
    {
        return new class ($keys, $throws) implements OnlineMediaStorage {
            /**
             * @param list<string> $keys
             */
            public function __construct(
                private readonly array $keys,
                private readonly bool $throws,
            ) {
            }

            public function presignPut(OnlineEntryMedia $media): PresignedUpload
            {
                throw new RuntimeException('Not used');
            }

            public function presignGet(OnlineEntryMedia $media, int $ttlSeconds, null|string $downloadName = null): string
            {
                throw new RuntimeException('Not used');
            }

            public function downloadTo(OnlineMediaStore $store, string $key, string $path): int
            {
                throw new RuntimeException('Not used');
            }

            public function storeFile(OnlineMediaStore $store, string $key, string $path, string $contentType): int
            {
                throw new RuntimeException('Not used');
            }

            public function head(OnlineEntryMedia $media): null|int
            {
                return null;
            }

            public function inspect(OnlineEntryMedia $media): null|OnlineMediaObject
            {
                return null;
            }

            public function delete(OnlineEntryMedia $media): void
            {
                throw new RuntimeException('Not used');
            }

            public function listObjects(OnlineMediaStore $store, string $prefix, null|string $startAfter, int $limit): OnlineMediaObjectList
            {
                if ($this->throws) {
                    throw new RuntimeException('The store said 503');
                }

                return new OnlineMediaObjectList([], null);
            }

            public function deleteObjects(OnlineMediaStore $store, array $keys): array
            {
                if ($this->throws) {
                    throw new RuntimeException('The store said 503');
                }

                return array_values(array_intersect($keys, $this->keys));
            }

            public function probe(OnlineMediaStore $store): bool
            {
                return true;
            }
        };
    }
}
