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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;

/**
 * A phone that gets pushes for the player signed in on it (docs/features/mobile-apps/push-notifications.md). One row
 * per app installation: the token moves with the installation, the installation with whoever is signed in. Removed on
 * sign-out, by the foreign key when the account is deleted, and when APNs / FCM say the token is dead.
 */
#[Entity]
#[Index(columns: ['player_id'])]
// Not unique: the unit of work writes a moved token's new row before it deletes the old one (RegisterPushDeviceHandler
// deletes it in the same flush)
#[Index(columns: ['token'])]
class PushDevice
{
    /** The first version with the bridge component `live-card` */
    public const string DRAWS_LIVE_CARDS_FROM = '1.6.0';

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public Player $player,
        // A uuid the app makes once per installation - the same phone after a reinstall is a new installation
        #[Immutable]
        #[Column(length: 64, unique: true)]
        public string $installationId,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(enumType: PushPlatform::class)]
        public PushPlatform $platform,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT)]
        public string $token,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(enumType: PushEnvironment::class)]
        public PushEnvironment $environment,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 32)]
        public string $appVersion,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $lastSeenAt,
    ) {
    }

    /**
     * Cards on the lock screen (docs/features/mobile-apps/lock-screen.md). Anything but plain numbers is a version we do not know.
     */
    public function drawsLiveCards(): bool
    {
        return self::isVersionWithLiveCards($this->appVersion);
    }

    public static function isVersionWithLiveCards(string $appVersion): bool
    {
        return preg_match('/^\d+(\.\d+)+$/D', $appVersion) === 1
            && version_compare($appVersion, self::DRAWS_LIVE_CARDS_FROM, '>=');
    }

    /**
     * The app told us its token again: it may be a new one (tokens rotate), and somebody else may be signed in now.
     */
    public function refresh(
        Player $player,
        PushPlatform $platform,
        string $token,
        PushEnvironment $environment,
        string $appVersion,
        DateTimeImmutable $now,
    ): void {
        $this->player = $player;
        $this->platform = $platform;
        $this->token = $token;
        $this->environment = $environment;
        $this->appVersion = $appVersion;
        $this->lastSeenAt = $now;
    }
}
