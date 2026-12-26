<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\ClearComparisonLineUp;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\DeleteCollection;
use SpeedPuzzling\Web\Message\DeleteGallery;
use SpeedPuzzling\Web\Message\PutCollectionViewerBack;
use SpeedPuzzling\Web\Message\PutComparisonSubjectsBack;
use SpeedPuzzling\Web\Message\PutFavoritePlayerBack;
use SpeedPuzzling\Web\Message\PutGalleryViewerBack;
use SpeedPuzzling\Web\Message\PutPrivateProfileViewerBack;
use SpeedPuzzling\Web\Message\RemoveComparisonSubject;
use SpeedPuzzling\Web\MessageHandler\AllowPrivateProfileViewerHandler;
use SpeedPuzzling\Web\Query\GetComparisonLineUp;
use SpeedPuzzling\Web\Results\ComparisonLineUpItem;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ComparisonSubjectFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\ComparisonLimits;
use SpeedPuzzling\Web\Value\ComparisonSubjectBack;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Undo after a person was taken off a list (docs/features/undo.md "People"): exactly what was there comes back, once, and only
 * through the gates that adding somebody passes.
 */
final class PutPeopleBackHandlersTest extends KernelTestCase
{
    // A member with a custom collection and full line-ups; ADMIN is a member too, REGULAR is not
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PERSON = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string DAY = '2025-03-04 05:06:07';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->delete('user_block', ['blocker_id' => self::OWNER]);
        $this->database->delete('private_profile_viewer', ['owner_id' => self::OWNER]);
        $this->database->delete('collection_viewer', ['owner_id' => self::OWNER]);
    }

    public function testTheDayComesBackAndUndoTwiceIsOnePerson(): void
    {
        $album = $this->album();

        $undo = [$this->toProfile(), $this->toCollection(self::COLLECTION, CollectionLevel::Manage), $this->toGallery($album)];

        foreach ([...$undo, ...$undo] as $message) {
            $this->messageBus->dispatch($message);
        }

        self::assertSame([[self::PERSON, self::DAY]], $this->rows('SELECT viewer_id, added_at FROM private_profile_viewer WHERE owner_id = :owner'));
        self::assertSame([[self::PERSON, self::DAY]], $this->rows('SELECT viewer_id, added_at FROM collection_viewer WHERE owner_id = :owner'));
        self::assertSame([[self::PERSON, self::DAY]], $this->rows('SELECT viewer_id, added_at FROM gallery_viewer WHERE owner_id = :owner'));
        self::assertSame(CollectionLevel::Manage->value, $this->database->fetchOne('SELECT level FROM collection_viewer WHERE owner_id = :owner', ['owner' => self::OWNER]));
    }

    public function testSomebodyAddedAgainMeanwhileKeepsWhatTheyMayDoNow(): void
    {
        $this->messageBus->dispatch($this->toCollection(self::COLLECTION, CollectionLevel::See));
        $this->messageBus->dispatch($this->toCollection(self::COLLECTION, CollectionLevel::Manage));

        self::assertSame([[CollectionLevel::See->value]], $this->rows('SELECT level FROM collection_viewer WHERE owner_id = :owner'));
    }

    public function testADayInTheFutureIsToday(): void
    {
        $this->messageBus->dispatch(new PutPrivateProfileViewerBack(self::OWNER, self::PERSON, new DateTimeImmutable('2099-01-01')));

        self::assertSame(
            [[true]],
            $this->rows('SELECT added_at <= ' . TestClock::SQL_NOW . ' FROM private_profile_viewer WHERE owner_id = :owner'),
        );
    }

    public function testAfterTheMembershipEndedOnlyWhatIsFreeComesBack(): void
    {
        $this->database->delete('membership', ['player_id' => self::OWNER]);

        $this->assertRefused($this->toProfile());
        $this->assertRefused($this->toCollection(self::COLLECTION, CollectionLevel::See));

        $this->messageBus->dispatch($this->toCollection(null, CollectionLevel::See));
        self::assertSame([[self::PERSON]], $this->rows('SELECT viewer_id FROM collection_viewer WHERE owner_id = :owner'));
    }

    public function testSomebodyBlockedSinceStaysAway(): void
    {
        $album = $this->album();
        $this->messageBus->dispatch(new BlockUser(self::OWNER, self::PERSON));

        $this->assertRefused($this->toProfile());
        $this->assertRefused($this->toCollection(self::COLLECTION, CollectionLevel::See));
        $this->assertRefused($this->toGallery($album));
        $this->assertRefused(new PutFavoritePlayerBack(self::OWNER, self::PERSON));
    }

    /**
     * A refusal would tell the owner that the person blocked them, or that a moderator keeps the two apart
     */
    public function testABlockTheOwnerDoesNotKnowOfIsNotGivenAway(): void
    {
        $this->messageBus->dispatch(new BlockUser(self::PERSON, self::OWNER));
        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :owner, :person, " . TestClock::SQL_NOW . ", 'admin')",
            ['owner' => self::OWNER, 'person' => self::PERSON],
        );

        $this->messageBus->dispatch($this->toProfile());
        $this->messageBus->dispatch($this->toCollection(self::COLLECTION, CollectionLevel::See));
        $this->messageBus->dispatch($this->toGallery($this->album()));
        $this->messageBus->dispatch(new PutFavoritePlayerBack(self::OWNER, self::PERSON));

        self::assertCount(1, $this->rows('SELECT viewer_id FROM private_profile_viewer WHERE owner_id = :owner'));
        self::assertCount(1, $this->rows('SELECT viewer_id FROM collection_viewer WHERE owner_id = :owner'));
        self::assertCount(1, $this->rows('SELECT v.viewer_id FROM gallery_viewer v JOIN gallery g ON g.id = v.gallery_id WHERE g.owner_id = :owner'));
        $favorites = $this->database->fetchOne('SELECT favorite_players FROM player WHERE id = :owner', ['owner' => self::OWNER]);
        self::assertIsString($favorites);
        self::assertStringContainsString(self::PERSON, $favorites);
    }

    public function testAFullListTakesNobodyBack(): void
    {
        $album = $this->album();
        $this->fillUp('private_profile_viewer', AllowPrivateProfileViewerHandler::MAX_VIEWERS);
        $this->fillUp('collection_viewer', CollectionViewer::MAX_PER_COLLECTION, ['collection_id' => self::COLLECTION]);
        $this->fillUp('gallery_viewer', GalleryViewer::MAX_PER_GALLERY, ['gallery_id' => $album]);

        $this->assertRefused($this->toProfile());
        $this->assertRefused($this->toCollection(self::COLLECTION, CollectionLevel::See));
        $this->assertRefused($this->toGallery($album));
    }

    public function testNobodyComesBackToAListThatIsGoneOrSomebodyElses(): void
    {
        $album = $this->album();
        $this->messageBus->dispatch(new DeleteGallery($album, self::OWNER));
        $this->messageBus->dispatch(new DeleteCollection(self::COLLECTION, self::OWNER));

        $this->assertRefused($this->toGallery($album), GalleryNotFound::class);
        $this->assertRefused($this->toCollection(self::COLLECTION, CollectionLevel::See), CollectionNotFound::class);
        $this->assertRefused($this->toCollection(CollectionFixture::COLLECTION_PRIVATE, CollectionLevel::See), CollectionNotFound::class);
    }

    public function testNobodyComesToTheirOwnList(): void
    {
        $now = new DateTimeImmutable(self::DAY);

        $this->assertRefused(new PutPrivateProfileViewerBack(self::OWNER, self::OWNER, $now));
        $this->assertRefused(new PutCollectionViewerBack(self::OWNER, null, self::OWNER, CollectionLevel::See, $now));
        $this->assertRefused(new PutGalleryViewerBack($this->album(), self::OWNER, self::OWNER, $now));
        $this->assertRefused(new PutFavoritePlayerBack(self::OWNER, self::OWNER));
    }

    public function testAFavoriteComesBackOnce(): void
    {
        $this->messageBus->dispatch(new PutFavoritePlayerBack(self::OWNER, self::PERSON));
        $this->messageBus->dispatch(new PutFavoritePlayerBack(self::OWNER, self::PERSON));

        $favorites = $this->database->fetchOne('SELECT favorite_players FROM player WHERE id = :owner', ['owner' => self::OWNER]);
        self::assertIsString($favorites);
        self::assertSame(1, substr_count($favorites, self::PERSON));
    }

    public function testOneOfTheLineUpStandsInTheirOldPlaceAgain(): void
    {
        $before = $this->lineUp(self::OWNER);
        $back = $this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_ADMIN);
        $this->messageBus->dispatch(new RemoveComparisonSubject(self::OWNER, ComparisonSubjectFixture::STRIPE_ADMIN));
        self::assertNotEquals($before, $this->lineUp(self::OWNER));

        $this->messageBus->dispatch(new PutComparisonSubjectsBack(self::OWNER, [$back]));
        $this->messageBus->dispatch(new PutComparisonSubjectsBack(self::OWNER, [$back]));

        self::assertEquals($before, $this->lineUp(self::OWNER));
    }

    public function testAClearedLineUpIsAsItWas(): void
    {
        $before = $this->lineUp(self::OWNER);
        $back = [$this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_ADMIN), $this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_REGULAR)];
        $this->messageBus->dispatch(new ClearComparisonLineUp(self::OWNER, ComparisonKind::Solo));

        $this->messageBus->dispatch(new PutComparisonSubjectsBack(self::OWNER, $back));

        self::assertEquals($before, $this->lineUp(self::OWNER));
    }

    public function testAPairComesBackToo(): void
    {
        $before = $this->lineUp(self::OWNER);
        $back = $this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_PAIR);
        $this->messageBus->dispatch(new RemoveComparisonSubject(self::OWNER, ComparisonSubjectFixture::STRIPE_PAIR));

        $this->messageBus->dispatch(new PutComparisonSubjectsBack(self::OWNER, [$back]));

        self::assertEquals($before, $this->lineUp(self::OWNER));
    }

    public function testAllOfTheLineUpOrNobody(): void
    {
        $back = [$this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_ADMIN), $this->back(self::OWNER, ComparisonSubjectFixture::STRIPE_REGULAR)];
        $this->messageBus->dispatch(new ClearComparisonLineUp(self::OWNER, ComparisonKind::Solo));
        $cleared = $this->lineUp(self::OWNER);
        // One of them hides from the viewer meanwhile
        $this->database->update('player', ['is_private' => 'true'], ['id' => PlayerFixture::PLAYER_REGULAR]);

        $this->assertRefused(new PutComparisonSubjectsBack(self::OWNER, $back));

        self::assertEquals($cleared, $this->lineUp(self::OWNER));
    }

    public function testAFullLineUpTakesNobodyBack(): void
    {
        // Free: two at most, and somebody else took the place
        $back = $this->back(PlayerFixture::PLAYER_REGULAR, ComparisonSubjectFixture::REGULAR_STRIPE);
        self::assertCount(ComparisonLimits::FREE, $this->lineUp(PlayerFixture::PLAYER_REGULAR));
        $this->database->update('comparison_subject', ['subject_player_id' => PlayerFixture::PLAYER_ADMIN], ['id' => ComparisonSubjectFixture::REGULAR_STRIPE]);

        $this->assertRefused(new PutComparisonSubjectsBack(PlayerFixture::PLAYER_REGULAR, [$back]));

        self::assertCount(ComparisonLimits::FREE, $this->lineUp(PlayerFixture::PLAYER_REGULAR));
    }

    private function toProfile(): PutPrivateProfileViewerBack
    {
        return new PutPrivateProfileViewerBack(self::OWNER, self::PERSON, new DateTimeImmutable(self::DAY));
    }

    private function toCollection(null|string $collectionId, CollectionLevel $level): PutCollectionViewerBack
    {
        return new PutCollectionViewerBack(self::OWNER, $collectionId, self::PERSON, $level, new DateTimeImmutable(self::DAY));
    }

    private function toGallery(string $galleryId): PutGalleryViewerBack
    {
        return new PutGalleryViewerBack($galleryId, self::OWNER, self::PERSON, new DateTimeImmutable(self::DAY));
    }

    private function album(): string
    {
        $galleryId = Uuid::uuid7()->toString();
        $this->database->update('player', ['is_private' => 'false'], ['id' => self::OWNER]);
        $this->messageBus->dispatch(new CreateGallery($galleryId, self::OWNER, 'Album', null, GalleryVisibility::Chosen, privateOwnerConfirmed: true));

        return $galleryId;
    }

    /**
     * @param array<string, string> $extra
     */
    private function fillUp(string $table, int $rows, array $extra = []): void
    {
        $columns = implode('', array_map(static fn (string $column): string => ', ' . $column, array_keys($extra)));
        $values = implode('', array_map(static fn (string $column): string => ', :' . $column, array_keys($extra)));

        for ($i = 0; $i < $rows; $i++) {
            $playerId = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                'INSERT INTO player (id, code, registered_at) VALUES (:id, :code, ' . TestClock::SQL_NOW . ')',
                ['id' => $playerId, 'code' => 'f' . substr($playerId, -10)],
            );
            $this->database->executeStatement(
                "INSERT INTO {$table} (id, owner_id, viewer_id, added_at{$columns}) VALUES (gen_uuid_v7(), :owner, :viewer, " . TestClock::SQL_NOW . "{$values})",
                ['owner' => self::OWNER, 'viewer' => $playerId] + $extra,
            );
        }
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    private function assertRefused(object $message, string $exception = CanNotBePutBack::class): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $caught) {
            self::assertInstanceOf($exception, $caught);

            return;
        }

        self::fail($message::class . ' was not refused');
    }

    /**
     * @return list<list<mixed>>
     */
    private function rows(string $query): array
    {
        return $this->database->fetchAllNumeric($query, ['owner' => self::OWNER]);
    }

    /**
     * @return list<ComparisonLineUpItem>
     */
    private function lineUp(string $playerId): array
    {
        return self::getContainer()->get(GetComparisonLineUp::class)->forPlayer($playerId);
    }

    private function back(string $playerId, string $rowId): ComparisonSubjectBack
    {
        $item = array_find($this->lineUp($playerId), static fn (ComparisonLineUpItem $item): bool => $item->rowId === $rowId);
        self::assertNotNull($item);

        // As the page sends it
        $back = ComparisonSubjectBack::tryFromField(ComparisonSubjectBack::of($item)->toField());
        self::assertNotNull($back);

        return $back;
    }
}
