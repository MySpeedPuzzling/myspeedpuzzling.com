<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryManageItems;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\GalleryManageItem;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The owner's page of an album (`my_gallery`, docs/features/galleries.md §3.2 "Two owner views") greys exactly the items
 * a guest with the link is not shown: GetGalleryManageItems' "shown" agrees with GetSharedResultPhotos::ofGallery() for
 * every reason an item can be out - and names that reason.
 */
final class GetGalleryManageItemsTest extends KernelTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;

    public function testEveryReasonAndItsAgreementWithTheGuestsListing(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        $shown = PuzzleSolvingTimeFixture::TIME_08;
        $onlyYou = PuzzleSolvingTimeFixture::TIME_06;
        $needsVerification = PuzzleSolvingTimeFixture::TIME_07;
        $hiddenPuzzle = PuzzleSolvingTimeFixture::TIME_09;
        $privateTeammate = PuzzleSolvingTimeFixture::TIME_12; // with Jane, who is private
        $teammateDecides = PuzzleSolvingTimeFixture::TIME_41; // Jane will track it, John stays a member
        $notYours = PuzzleSolvingTimeFixture::TIME_01;

        foreach ([$shown, $needsVerification, $hiddenPuzzle, $privateTeammate, $notYours] as $timeId) {
            $this->photo($connection, $timeId, true);
        }

        $this->photo($connection, $onlyYou, false);
        $this->photo($connection, $teammateDecides, false);

        $galleryId = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($galleryId, self::JOHN, 'All of them', null, GalleryVisibility::Link, resultIds: [
            $shown, $onlyYou, $needsVerification, $hiddenPuzzle, $privateTeammate, $teammateDecides, $notYours,
        ]));

        $connection->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => $needsVerification]);
        $connection->executeStatement("UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)", ['id' => $hiddenPuzzle]);
        $connection->executeStatement('UPDATE puzzle_solving_time SET player_id = :jane WHERE id = :id', ['jane' => self::JANE, 'id' => $teammateDecides]);
        $connection->executeStatement('UPDATE puzzle_solving_time SET player_id = :other WHERE id = :id', ['other' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => $notYours]);

        $items = self::getContainer()->get(GetGalleryManageItems::class)->of($galleryId, self::JOHN);
        $states = [];

        foreach ($items as $item) {
            $states[$item->resultId] = $item->state->value;
        }

        self::assertSame([
            $shown => 'shown',
            $onlyYou => 'only_you',
            $needsVerification => 'needs_verification',
            $hiddenPuzzle => 'hidden_puzzle',
            $privateTeammate => 'private_teammate',
            $teammateDecides => 'teammate_decides',
            $notYours => 'not_yours',
        ], $states);
        self::assertSame([], array_values(array_filter($items, static fn (GalleryManageItem $item): bool => $item->resultId === $notYours && $item->photos !== [])), 'No photo of a result no longer theirs');

        // A guest with the link: exactly the shown ones
        $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsString($token);
        $view = self::getContainer()->get(GetGallery::class)->byTokenForGuests($token);
        self::assertNotNull($view);
        $listed = array_values(array_unique(array_map(
            static fn (SharedResultPhoto $photo): string => $photo->timeId,
            self::getContainer()->get(GetSharedResultPhotos::class)->ofGallery($view, GalleryResolvedBy::Token, 100),
        )));

        // …which is exactly the one item the owner's page does not grey (the states above)
        self::assertSame([$shown], $listed, 'A guest with the link: only the shown finish');
    }

    private function photo(Connection $connection, string $timeId, bool $public): void
    {
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $timeId . '.jpg', 'id' => $timeId]);

        if ($public) {
            $connection->executeStatement(
                'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
                ['id' => $timeId],
            );
        }
    }
}
