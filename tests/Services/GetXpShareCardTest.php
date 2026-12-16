<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Services\GetXpShareCard;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetXpShareCardTest extends KernelTestCase
{
    /**
     * The card names the player and their address (docs/features/profile-link.md): a code can go to somebody else, so a
     * card drawn before the change is never served again
     */
    public function testAChangedCodeOrPrivacyGetsACardOfItsOwn(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $cards = $container->get(GetXpShareCard::class);
        $connection = $container->get(Connection::class);
        $seen = [];

        foreach (["code = 'annaone', is_private = false", "code = 'annatwo', is_private = false", "code = 'annatwo', is_private = true"] as $change) {
            $connection->executeStatement("UPDATE player SET {$change} WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
            $container->get(EntityManagerInterface::class)->clear();
            $card = $cards->forPlayer(PlayerFixture::PLAYER_REGULAR, 'level-up');
            self::assertSame($card, $cards->forPlayer(PlayerFixture::PLAYER_REGULAR, 'level-up'));
            $seen[] = hash('xxh128', $card);
        }

        self::assertCount(3, array_unique($seen));
        $kept = array_filter($container->get(Filesystem::class)->listContents('players/' . PlayerFixture::PLAYER_REGULAR)->toArray(), static fn ($file): bool => str_contains($file->path(), '/xp-card-'));
        self::assertCount(3, $kept);
    }
}
