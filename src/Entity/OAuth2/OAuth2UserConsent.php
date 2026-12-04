<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity\OAuth2;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Player;

#[Entity]
#[Table(name: 'oauth2_user_consent')]
#[Index(name: 'idx_oauth2_user_consent_player_client', columns: ['player_id', 'client_identifier'])]
class OAuth2UserConsent
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $lastUsedAt = null;

    /**
     * @param array<string> $scopes
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Column]
        #[Immutable]
        public string $clientIdentifier,
        #[Column(type: Types::JSON)]
        public array $scopes,
        #[Column]
        #[Immutable]
        public DateTimeImmutable $consentedAt,
    ) {
    }

    /**
     * @param array<string> $scopes
     */
    public function updateScopes(array $scopes): void
    {
        // A list, never keyed: array_unique() keeps the keys, and a gap makes the JSON column an object
        $this->scopes = array_values(array_unique($scopes));
    }

    /**
     * Stamped from the API usage counters (FlushApiUsageHandler), never moved back -
     * the counters of several days are copied in no particular order.
     */
    public function markUsedAt(DateTimeImmutable $usedAt): void
    {
        if ($this->lastUsedAt === null || $this->lastUsedAt < $usedAt) {
            $this->lastUsedAt = $usedAt;
        }
    }
}
