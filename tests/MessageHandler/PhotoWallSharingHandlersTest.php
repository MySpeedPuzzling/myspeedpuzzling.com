<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\ResetPhotoWallLink;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Share my photos" (docs/features/galleries.md §4.1, D5, D15): SharePhotoWall / StopSharingPhotoWall /
 * ResetPhotoWallLink on the one photo wall row of a player.
 */
final class PhotoWallSharingHandlersTest extends KernelTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheFirstShareCreatesTheWallSharedByLinkAndASecondTapChangesNothing(): void
    {
        self::assertNull($this->wall(self::JOHN));

        $this->dispatch(new SharePhotoWall(self::JOHN));
        $wall = $this->wall(self::JOHN);
        self::assertNotNull($wall);
        self::assertSame('link', $wall['visibility']);
        self::assertSame('photo_wall', $wall['source']);
        self::assertSame(22, strlen($wall['share_token']));
        self::assertFalse($wall['link_shared_while_private']);

        $this->dispatch(new SharePhotoWall(self::JOHN));
        self::assertSame($wall, $this->wall(self::JOHN), 'A double tap: still one row, the same link');
        self::assertSame(1, $this->wallCount(self::JOHN));
    }

    public function testAPrivatePlayerSharesOnlyAfterTheWarning(): void
    {
        try {
            $this->dispatch(new SharePhotoWall(self::JANE));
            self::fail('A private player must confirm the warning');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PrivateOwnerMustConfirmLink::class, $exception->getPrevious());
        }

        self::assertNull($this->wall(self::JANE), 'Nothing was created');

        $this->dispatch(new SharePhotoWall(self::JANE, privateOwnerConfirmed: true));
        $wall = $this->wall(self::JANE);
        self::assertNotNull($wall);
        self::assertSame('link', $wall['visibility']);
        self::assertTrue($wall['link_shared_while_private']);
    }

    public function testAPausedLinkIsConfirmedWithItsOwnToken(): void
    {
        $this->dispatch(new SharePhotoWall(self::JOHN));
        $token = $this->wall(self::JOHN)['share_token'] ?? null;
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::JOHN]);
        self::getContainer()->get('doctrine')->getManager()->clear();

        try {
            $this->dispatch(new SharePhotoWall(self::JOHN));
            self::fail('Paused: the warning first');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PrivateOwnerMustConfirmLink::class, $exception->getPrevious());
        }

        $this->dispatch(new SharePhotoWall(self::JOHN, privateOwnerConfirmed: true));
        $wall = $this->wall(self::JOHN);
        self::assertNotNull($wall);
        self::assertSame($token, $wall['share_token'], 'Confirming a Paused link keeps the link people have');
        self::assertTrue($wall['link_shared_while_private']);
    }

    public function testAfterAStopSharingAgainGivesANewLinkUnlessTheOldOneIsAskedFor(): void
    {
        $this->dispatch(new SharePhotoWall(self::JOHN));
        $first = $this->wall(self::JOHN)['share_token'] ?? null;

        $this->dispatch(new StopSharingPhotoWall(self::JOHN));
        $stopped = $this->wall(self::JOHN);
        self::assertNotNull($stopped);
        self::assertSame('only_me', $stopped['visibility']);
        self::assertNotNull($stopped['link_stopped_at']);
        self::assertSame($first, $stopped['share_token'], 'The row and the token are kept');

        $this->dispatch(new SharePhotoWall(self::JOHN));
        $second = $this->wall(self::JOHN)['share_token'] ?? null;
        self::assertNotSame($first, $second, 'Share again = a new link');

        $this->dispatch(new StopSharingPhotoWall(self::JOHN));
        $this->dispatch(new SharePhotoWall(self::JOHN, reuseOldLink: true));
        $wall = $this->wall(self::JOHN);
        self::assertNotNull($wall);
        self::assertSame($second, $wall['share_token'], '"Use the old link again"');
        self::assertSame('link', $wall['visibility']);
        self::assertNull($wall['link_stopped_at']);
    }

    public function testResetGivesANewLinkAndStopWithoutAWallIsNothing(): void
    {
        $this->dispatch(new StopSharingPhotoWall(self::JOHN));
        self::assertNull($this->wall(self::JOHN), 'Stopping what was never shared creates nothing');

        try {
            $this->dispatch(new ResetPhotoWallLink(self::JOHN));
            self::fail('Nothing to reset');
        } catch (GalleryNotFound) {
            // A 404 of its own (UnwrapHttpExceptionMiddleware)
        }

        $this->dispatch(new SharePhotoWall(self::JOHN));
        $first = $this->wall(self::JOHN)['share_token'] ?? null;
        $this->dispatch(new ResetPhotoWallLink(self::JOHN));
        $wall = $this->wall(self::JOHN);
        self::assertNotNull($wall);
        self::assertNotSame($first, $wall['share_token']);
        self::assertSame('link', $wall['visibility']);
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    /**
     * @return null|array{source: string, visibility: string, share_token: string, link_stopped_at: null|string, link_shared_while_private: bool}
     */
    private function wall(string $playerId): null|array
    {
        /** @var false|array{source: string, visibility: string, share_token: string, link_stopped_at: null|string, link_shared_while_private: bool} $row */
        $row = $this->connection()->fetchAssociative(
            "SELECT source, visibility, share_token, link_stopped_at, link_shared_while_private FROM gallery WHERE owner_id = :id AND source = 'photo_wall'",
            ['id' => $playerId],
        );

        return $row === false ? null : $row;
    }

    private function wallCount(string $playerId): int
    {
        $count = $this->connection()->fetchOne("SELECT COUNT(*) FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => $playerId]);
        assert(is_int($count));

        return $count;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
