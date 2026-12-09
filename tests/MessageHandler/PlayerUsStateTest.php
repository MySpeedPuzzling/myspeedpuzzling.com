<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Message\SetPlayerCountry;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\UsState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A player's US state (docs/features/us-states.md): saved only with the US as the country, dropped by any change of
 * the country, masked on a private profile like the country.
 */
final class PlayerUsStateTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testTheStateIsSavedWithTheUsAndCleared(): void
    {
        $this->messageBus->dispatch($this->editProfile('us', 'US-WI'));
        self::assertSame('US-WI', $this->storedState());

        // The short code is accepted too
        $this->messageBus->dispatch($this->editProfile('us', 'co'));
        self::assertSame('US-CO', $this->storedState());

        $this->messageBus->dispatch($this->editProfile('us', null));
        self::assertNull($this->storedState());
    }

    public function testAStateWithAnotherCountryOrAnUnknownCodeIsNotSaved(): void
    {
        $this->messageBus->dispatch($this->editProfile('gb', 'US-WI'));
        self::assertNull($this->storedState());

        $this->messageBus->dispatch($this->editProfile('us', 'US-XX'));
        self::assertNull($this->storedState());
    }

    public function testChangingTheCountryDropsTheState(): void
    {
        $this->messageBus->dispatch($this->editProfile('us', 'US-WI'));
        $this->messageBus->dispatch($this->editProfile('ca', 'US-WI'));
        self::assertNull($this->storedState());

        $this->messageBus->dispatch($this->editProfile('us', 'US-WI'));
        $this->messageBus->dispatch(new SetPlayerCountry(PlayerFixture::PLAYER_WITH_STRIPE, 'us'));
        self::assertSame('US-WI', $this->storedState(), 'Setting the same country keeps the state');

        $this->messageBus->dispatch(new SetPlayerCountry(PlayerFixture::PLAYER_WITH_STRIPE, 'de'));
        self::assertNull($this->storedState());
    }

    public function testTheProfileRowsCarryTheState(): void
    {
        $profiles = self::getContainer()->get(GetPlayerProfile::class);

        // Masking happens where the country's does (the header, API v1) - PrivateProfileCanaryTest pins the pages
        self::assertSame(UsState::WY, $profiles->byUserId(PlayerFixture::PLAYER_PRIVATE_USER_ID)->state);
        self::assertTrue($profiles->byId(PlayerFixture::PLAYER_PRIVATE)->isPrivate);
    }

    private function editProfile(string $country, null|string $state): EditProfile
    {
        return new EditProfile(
            playerId: PlayerFixture::PLAYER_WITH_STRIPE,
            name: PlayerFixture::PLAYER_WITH_STRIPE_NAME,
            country: $country,
            city: 'London',
            avatar: null,
            bio: null,
            facebook: null,
            instagram: null,
            twitch: null,
            timezone: 'Europe/London',
            birthYear: null,
            subdivisionCode: $state,
        );
    }

    private function storedState(): null|string
    {
        $value = $this->connection->fetchOne('SELECT subdivision_code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        return $value === false ? null : (is_string($value) ? $value : null);
    }
}
