<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\PickGalleryCover;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An album's card on the profile row / `player_galleries` / "Shared with you" (GetPlayerGalleries) shows each viewer the
 * count and cover the gallery page shows them (GetSharedResultPhotos' guest listing) - the two are separate statements,
 * pinned together here (the GetGalleryManageItemsTest pattern): a finish shown, one only John sees, one needing
 * verification and John's pair with Jane (private; Michael is on her list) - for a guest, a
 * stranger, Michael (also after he blocks Jane) and John himself (his own view = a guest's with the link).
 */
final class ProfileGalleriesParityTest extends WebTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;

    public function testTheCardCountsAndCoversWhatThePageShowsEveryViewer(): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $finishes = [
            PuzzleSolvingTimeFixture::TIME_06 => [2, true],   // shown, two photos
            PuzzleSolvingTimeFixture::TIME_07 => [1, true],   // needs verification (below)
            PuzzleSolvingTimeFixture::TIME_08 => [1, false],  // only John's
            PuzzleSolvingTimeFixture::TIME_12 => [3, true],   // the pair with Jane
        ];

        foreach ($finishes as $timeId => [$photos, $public]) {
            $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $timeId . '-1.jpg', 'id' => $timeId]);

            for ($position = 2; $position <= $photos; $position++) {
                $connection->executeStatement(
                    'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                    ['id' => $timeId, 'path' => 'players/p/' . $timeId . '-' . $position . '.jpg', 'position' => $position],
                );
            }

            if ($public) {
                $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => $timeId]);
            }
        }

        $connection->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_07]);
        $album = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new CreateGallery($album, self::JOHN, 'Parity', null, GalleryVisibility::Profile, resultIds: array_keys($finishes)));
        $bus->dispatch(new PickGalleryCover($album, self::JOHN, PuzzleSolvingTimeFixture::TIME_12));
        $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $album]);
        self::assertIsString($token);

        $expected = [
            'guest' => [2, 'TIME_06'],
            'stranger' => [2, 'TIME_06'],
            'michael' => [5, 'TIME_12'],
            'michael, Jane blocked' => [2, 'TIME_06'],
            'john' => [2, 'TIME_06'],
        ];
        $viewers = [
            'guest' => null,
            'stranger' => PlayerFixture::PLAYER_ADMIN,
            'michael' => PlayerFixture::PLAYER_WITH_FAVORITES,
            'michael, Jane blocked' => PlayerFixture::PLAYER_WITH_FAVORITES,
            'john' => self::JOHN,
        ];
        $names = ['TIME_06' => PuzzleSolvingTimeFixture::TIME_06, 'TIME_12' => PuzzleSolvingTimeFixture::TIME_12];

        foreach ($viewers as $label => $viewer) {
            if ($label === 'michael, Jane blocked') {
                $connection->executeStatement(
                    "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_random_uuid(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                    ['blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_PRIVATE],
                );
            }

            $this->as($browser, $viewer);
            $page = $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseIsSuccessful($label);
            $pageCount = (int) preg_replace('~\D~', '', (string) preg_replace('~^.*·~', '', $page->filter('[data-testid="gallery-counts"]')->text()));

            $card = $browser->request('GET', '/en/player-profile/' . self::JOHN . '/galleries')->filter('[data-testid="gallery-card"]');
            self::assertCount(1, $card, $label);
            $cardCount = (int) preg_replace('~\D~', '', $card->filter('.card-body .fs-sm')->last()->text());
            $cover = (string) $card->filter('img')->attr('src');

            [$count, $coverOf] = $expected[$label];
            self::assertSame($count, $pageCount, "{$label}: the page");
            self::assertSame($pageCount, $cardCount, "{$label}: the card counts what the page shows");
            self::assertStringContainsString($names[$coverOf] . '-1.jpg', $cover, "{$label}: the cover");
        }
    }

    private function as(KernelBrowser $browser, null|string $viewer): void
    {
        $browser->getCookieJar()->clear();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }
    }
}
