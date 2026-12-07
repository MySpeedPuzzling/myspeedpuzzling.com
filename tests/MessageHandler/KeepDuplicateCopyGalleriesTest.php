<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\KeepDuplicateCopy;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\DuplicateResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Keep this one" (docs/features/duplicate-results.md): what albums and event hides said about the deleted copy moves
 * to the kept result (docs/features/galleries.md §4.7) - Dana keeps TIME_STRONG_A, TIME_STRONG_B goes.
 */
final class KeepDuplicateCopyGalleriesTest extends KernelTestCase
{
    private const string DANA = DuplicateResultsFixture::PLAYER_TWINS;
    private const string KEPT = DuplicateResultsFixture::TIME_STRONG_A;
    private const string COPY = DuplicateResultsFixture::TIME_STRONG_B;

    private const string ALBUM_WITH_COPY = '018d000a-0000-0000-0000-0000000000a1';
    private const string ALBUM_WITH_BOTH = '018d000a-0000-0000-0000-0000000000a2';
    private const string SOMEBODY_ELSES_ALBUM = '018d000a-0000-0000-0000-0000000000a3';
    private const string PHOTO_WALL = '018d000a-0000-0000-0000-0000000000a4';

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAlbumItemsCoversAndHidesFollowTheKeptResult(): void
    {
        $this->gallery(self::ALBUM_WITH_COPY, self::DANA, 'album', cover: self::COPY, items: [self::COPY]);
        $this->gallery(self::ALBUM_WITH_BOTH, self::DANA, 'album', cover: self::COPY, items: [self::KEPT, self::COPY]);
        // Not Dana's album: the kept result is not its owner's to show (D3)
        $this->gallery(self::SOMEBODY_ELSES_ALBUM, PlayerFixture::PLAYER_REGULAR, 'album', cover: self::COPY, items: [self::COPY]);
        $this->gallery(self::PHOTO_WALL, self::DANA, 'photo_wall', cover: self::COPY, items: []);
        $this->hide(CompetitionFixture::COMPETITION_WJPC_2024, self::COPY);
        $this->hide(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, self::COPY);
        $this->hide(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, self::KEPT);

        $this->keep();

        self::assertFalse($this->database->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => self::COPY]));

        self::assertSame([self::KEPT], $this->items(self::ALBUM_WITH_COPY), 'The item moved');
        self::assertSame(self::KEPT, $this->cover(self::ALBUM_WITH_COPY));

        self::assertSame([self::KEPT], $this->items(self::ALBUM_WITH_BOTH), 'One item per result: the copy\'s went');
        self::assertSame(self::KEPT, $this->cover(self::ALBUM_WITH_BOTH));

        self::assertSame([], $this->items(self::SOMEBODY_ELSES_ALBUM));
        self::assertNull($this->cover(self::SOMEBODY_ELSES_ALBUM), 'Back to the first item');

        self::assertSame(self::KEPT, $this->cover(self::PHOTO_WALL));

        self::assertSame(
            [CompetitionFixture::COMPETITION_WJPC_2024 => self::KEPT, CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024 => self::KEPT],
            $this->hides(),
        );
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM event_hidden_result WHERE competition_id = :event', ['event' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]));
    }

    /**
     * @param list<string> $items
     */
    private function gallery(string $id, string $ownerId, string $source, null|string $cover, array $items): void
    {
        $this->database->executeStatement(
            'INSERT INTO gallery (id, owner_id, source, title, description, visibility, share_token, link_shared_while_private, cover_solving_time_id, created_at, updated_at) VALUES (:id, :owner, :source, :title, NULL, \'link\', :token, false, :cover, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'owner' => $ownerId, 'source' => $source, 'title' => $source === 'album' ? 'Album' : null, 'token' => OnlineToken::generate(), 'cover' => $cover],
        );

        foreach ($items as $index => $timeId) {
            $this->database->executeStatement(
                'INSERT INTO gallery_item (id, gallery_id, puzzle_solving_time_id, sort, added_at) VALUES (:id, :gallery, :time, :sort, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'gallery' => $id, 'time' => $timeId, 'sort' => $index + 1],
            );
        }
    }

    private function hide(string $competitionId, string $timeId): void
    {
        $this->database->executeStatement(
            'INSERT INTO event_hidden_result (id, competition_id, puzzle_solving_time_id, hidden_by_id, hidden_at) VALUES (:id, :event, :time, NULL, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'event' => $competitionId, 'time' => $timeId],
        );
    }

    private function keep(): void
    {
        $caseId = $this->database->fetchOne(
            'SELECT id FROM result_duplicate_case WHERE player_id = :playerId AND time_a_id = :timeAId',
            ['playerId' => self::DANA, 'timeAId' => self::KEPT],
        );
        assert(is_string($caseId));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new KeepDuplicateCopy($caseId, self::KEPT, self::DANA));
    }

    /**
     * @return list<string>
     */
    private function items(string $galleryId): array
    {
        /** @var list<string> $items */
        $items = $this->database->fetchFirstColumn('SELECT puzzle_solving_time_id FROM gallery_item WHERE gallery_id = :id ORDER BY sort', ['id' => $galleryId]);

        return $items;
    }

    private function cover(string $galleryId): null|string
    {
        $cover = $this->database->fetchOne('SELECT cover_solving_time_id FROM gallery WHERE id = :id', ['id' => $galleryId]);
        assert(is_string($cover) || $cover === null);

        return $cover;
    }

    /**
     * @return array<string, string> competition => result
     */
    private function hides(): array
    {
        /** @var array<string, string> $hides */
        $hides = $this->database->fetchAllKeyValue('SELECT competition_id, puzzle_solving_time_id FROM event_hidden_result ORDER BY competition_id');

        return $hides;
    }
}
