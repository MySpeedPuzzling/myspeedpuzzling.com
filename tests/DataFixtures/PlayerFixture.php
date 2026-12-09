<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\DataFixtures;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\UsState;

final class PlayerFixture extends Fixture
{
    public const string PLAYER_REGULAR = '018d0000-0000-0000-0000-000000000001';
    public const string PLAYER_REGULAR_USER_ID = 'auth0|regular001';
    public const string PLAYER_REGULAR_EMAIL = 'player1@speedpuzzling.cz';
    public const string PLAYER_REGULAR_NAME = 'John Doe';

    public const string PLAYER_PRIVATE = '018d0000-0000-0000-0000-000000000002';
    public const string PLAYER_PRIVATE_USER_ID = 'auth0|private002';
    public const string PLAYER_PRIVATE_EMAIL = 'player2@speedpuzzling.cz';
    public const string PLAYER_ADMIN = '018d0000-0000-0000-0000-000000000003';
    public const string PLAYER_ADMIN_EMAIL = 'admin@speedpuzzling.cz';

    public const string PLAYER_WITH_FAVORITES = '018d0000-0000-0000-0000-000000000004';
    public const string PLAYER_WITH_FAVORITES_USER_ID = 'auth0|fav004';
    public const string PLAYER_WITH_FAVORITES_EMAIL = 'player3@speedpuzzling.cz';
    public const string PLAYER_WITH_FAVORITES_NAME = 'Michael Johnson';

    public const string PLAYER_WITH_STRIPE = '018d0000-0000-0000-0000-000000000005';
    public const string PLAYER_WITH_STRIPE_USER_ID = 'auth0|stripe005';
    public const string PLAYER_WITH_STRIPE_EMAIL = 'player4@speedpuzzling.cz';
    public const string PLAYER_WITH_STRIPE_NAME = 'Sarah Williams';

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $regularPlayer = $this->createPlayer(
            id: self::PLAYER_REGULAR,
            code: 'player1',
            userId: self::PLAYER_REGULAR_USER_ID,
            name: self::PLAYER_REGULAR_NAME,
            country: 'cz',
            city: 'Prague',
        );
        $manager->persist($regularPlayer);
        $this->addReference(self::PLAYER_REGULAR, $regularPlayer);

        $privatePlayer = $this->createPlayer(
            id: self::PLAYER_PRIVATE,
            code: 'player2',
            userId: self::PLAYER_PRIVATE_USER_ID,
            name: 'Jane Smith',
            country: 'us',
            city: 'New York',
            isPrivate: true,
            // A state whose name is nowhere else in the fixtures - PrivateProfileCanaryTest's needle
            state: 'US-WY',
        );
        $manager->persist($privatePlayer);
        $this->addReference(self::PLAYER_PRIVATE, $privatePlayer);

        $adminPlayer = $this->createPlayer(
            id: self::PLAYER_ADMIN,
            code: 'admin',
            userId: 'auth0|admin003',
            name: 'Admin User',
            country: 'cz',
            city: 'Brno',
            isAdmin: true,
        );
        $manager->persist($adminPlayer);
        $this->addReference(self::PLAYER_ADMIN, $adminPlayer);

        $playerWithFavorites = $this->createPlayer(
            id: self::PLAYER_WITH_FAVORITES,
            code: 'player3',
            userId: 'auth0|fav004',
            name: 'Michael Johnson',
            country: 'de',
            city: 'Berlin',
        );
        $playerWithFavorites->addFavoritePlayer($regularPlayer);
        $playerWithFavorites->addFavoritePlayer($adminPlayer);
        $manager->persist($playerWithFavorites);
        $this->addReference(self::PLAYER_WITH_FAVORITES, $playerWithFavorites);

        $playerWithStripe = $this->createPlayer(
            id: self::PLAYER_WITH_STRIPE,
            code: 'player4',
            userId: self::PLAYER_WITH_STRIPE_USER_ID,
            name: self::PLAYER_WITH_STRIPE_NAME,
            country: 'gb',
            city: 'London',
            stripeCustomerId: 'cus_test_123456789',
            puzzleCollectionVisibility: CollectionVisibility::Public,
        );
        // The only fixture player with a time zone (docs/features/player-timezone.md) - the others have none
        $playerWithStripe->changeTimezone('Europe/London');
        $manager->persist($playerWithStripe);
        $this->addReference(self::PLAYER_WITH_STRIPE, $playerWithStripe);

        $manager->flush();
    }

    private function createPlayer(
        string $id,
        string $code,
        string $userId,
        string $name,
        null|string $country = null,
        null|string $city = null,
        bool $isPrivate = false,
        null|string $state = null,
        bool $isAdmin = false,
        null|string $stripeCustomerId = null,
        CollectionVisibility $puzzleCollectionVisibility = CollectionVisibility::Private,
    ): Player {
        $player = new Player(
            id: Uuid::fromString($id),
            code: $code,
            userId: $userId,
            name: $name,
            registeredAt: $this->clock->now(),
        );

        $player->changeProfile(
            name: $name,
            city: $city,
            country: $country,
            avatar: null,
            bio: null,
            facebook: null,
            instagram: null,
            twitch: null,
            state: UsState::fromCode($state),
        );

        if ($isPrivate) {
            $player->changeProfileVisibility(isPrivate: true);
        }

        if ($isAdmin) {
            $player->isAdmin = true;
        }

        if ($stripeCustomerId !== null) {
            $player->updateStripeCustomerId($stripeCustomerId);
        }

        $player->changePuzzleCollectionVisibility($puzzleCollectionVisibility);

        return $player;
    }
}
