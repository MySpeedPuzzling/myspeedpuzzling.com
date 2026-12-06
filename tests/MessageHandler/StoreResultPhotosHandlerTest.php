<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Message\StoreResultPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/result-photos.md - only who may change a result arranges its photos
 */
final class StoreResultPhotosHandlerTest extends KernelTestCase
{
    public function testSomebodyElsesResultIsRefused(): void
    {
        self::bootKernel();

        // The handler's own refusal reaches the caller (ResultPhotosForm logs it and tells the player)
        $this->expectException(CanNotModifyOtherPlayersTime::class);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StoreResultPhotos(
            solvingTimeId: PuzzleSolvingTimeFixture::TIME_01,
            playerId: PlayerFixture::PLAYER_ADMIN,
            refs: [],
        ));
    }
}
