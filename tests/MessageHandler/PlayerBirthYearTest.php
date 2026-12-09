<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\Export\PuzzleLibraryExportBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The player's year of birth (docs/features/player-birth-year.md): optional, only years BirthYear allows (1920 up to
 * the year of a 13-year-old - the suite's clock stands in 2026, so 2013), private - the owner's own row and download
 * carry it, nothing else does.
 */
final class PlayerBirthYearTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testTheYearIsSavedAndRemoved(): void
    {
        self::assertNull($this->storedBirthYear());

        $this->messageBus->dispatch($this->editProfile(1984));
        self::assertSame(1984, $this->storedBirthYear());

        // Removing it is how the player withdraws the consent
        $this->messageBus->dispatch($this->editProfile(null));
        self::assertNull($this->storedBirthYear());
    }

    public function testTheEdgesOfTheAllowedRange(): void
    {
        $this->messageBus->dispatch($this->editProfile(2013));
        self::assertSame(2013, $this->storedBirthYear());

        $this->messageBus->dispatch($this->editProfile(1920));
        self::assertSame(1920, $this->storedBirthYear());
    }

    public function testAYearOutsideTheRangeLeavesTheStoredOneAsItWas(): void
    {
        $this->messageBus->dispatch($this->editProfile(1990));

        foreach ([2014, 2026, 2030, 1919, 0, -5] as $year) {
            $this->messageBus->dispatch($this->editProfile($year));
            self::assertSame(1990, $this->storedBirthYear(), (string) $year);
        }
    }

    public function testOnlyTheOwnersRowAndDownloadCarryIt(): void
    {
        $this->messageBus->dispatch($this->editProfile(1977));

        $container = self::getContainer();
        $owner = $container->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID);
        self::assertSame(1977, $owner->birthYear);
        self::assertSame(1977, $container->get(PuzzleLibraryExportBuilder::class)->build($owner)->about['birth_year']);

        $public = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNull($public->birthYear, 'Private data stays off the public profile row');
    }

    private function editProfile(null|int $birthYear): EditProfile
    {
        return new EditProfile(
            playerId: PlayerFixture::PLAYER_WITH_STRIPE,
            name: PlayerFixture::PLAYER_WITH_STRIPE_NAME,
            country: 'gb',
            city: 'London',
            avatar: null,
            bio: null,
            facebook: null,
            instagram: null,
            twitch: null,
            timezone: 'Europe/London',
            birthYear: $birthYear,
            subdivisionCode: null,
        );
    }

    private function storedBirthYear(): null|int
    {
        $value = $this->connection->fetchOne('SELECT birth_year FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        return is_numeric($value) ? (int) $value : null;
    }
}
