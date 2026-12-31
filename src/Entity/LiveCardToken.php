<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\PushEnvironment;

/**
 * Where Apple takes a change of one card on one iPhone's lock screen (docs/features/mobile-apps/lock-screen.md "Tokens"), and,
 * under the card id STARTS_CARDS, where a card can be started. Android has none: its cards are told through PushDevice.
 *
 * A changed stopwatch finds its phones by the card's id, whoever's they are. Removed on sign-out, with the account, when the
 * card is over and when Apple says the token is dead; what is left is pruned (LiveCardTokenRepository).
 */
#[Entity]
#[UniqueConstraint(columns: ['installation_id', 'card_id'])]
#[Index(columns: ['card_id'])]
#[Index(columns: ['player_id'])]
class LiveCardToken
{
    public const string STARTS_CARDS = 'start';

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public Player $player,
        // The app's installation, the same as PushDevice::$installationId
        #[Immutable]
        #[Column(length: 64)]
        public string $installationId,
        #[Immutable]
        #[Column(length: 64)]
        public string $cardId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT)]
        public string $token,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(enumType: PushEnvironment::class)]
        public PushEnvironment $environment,
        // Only beside the token that starts cards: SHA-256 of the secret of the app's own calls, one per installation
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 64, nullable: true)]
        public null|string $secretHash,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $lastSeenAt,
    ) {
    }

    /**
     * Told again: Apple changes tokens, and somebody else may be signed in now. Without a new secret the old one stays.
     */
    public function refresh(Player $player, string $token, PushEnvironment $environment, null|string $secretHash, DateTimeImmutable $now): void
    {
        $this->player = $player;
        $this->token = $token;
        $this->environment = $environment;
        $this->secretHash = $secretHash ?? $this->secretHash;
        $this->lastSeenAt = $now;
    }
}
