<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * An account's authenticator app and backup codes (docs/features/auth-hardening/two-factor.md) - the table keeps the name
 * from the days when only admins had it. Setting it up again
 * makes a new row: the cookies of trusted devices are signed for the row's id, so they all end with the old one.
 */
#[Entity]
#[Table(name: 'admin_two_factor')]
class TwoFactor
{
    /**
     * The 30-second step of the last accepted code - that code and every older one is refused from then on
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BIGINT)]
    public int $lastUsedStep;

    /**
     * @param list<string> $backupCodeHashes
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public UserAccount $userAccount,
        // TwoFactorCrypto - never the plain secret
        #[Immutable]
        #[Column(type: Types::TEXT)]
        public string $encryptedSecret,
        // Of the codes not used yet
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::JSONB)]
        public array $backupCodeHashes,
        #[Immutable]
        #[Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public DateTimeImmutable $enabledAt,
        int $lastUsedStep,
    ) {
        $this->lastUsedStep = $lastUsedStep;
    }

    public function codeUsed(int $step): void
    {
        $this->lastUsedStep = max($this->lastUsedStep, $step);
    }

    public function useBackupCode(string $hash): bool
    {
        foreach ($this->backupCodeHashes as $index => $known) {
            if (hash_equals($known, $hash)) {
                $left = $this->backupCodeHashes;
                unset($left[$index]);
                $this->backupCodeHashes = array_values($left);

                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $hashes
     */
    public function replaceBackupCodes(array $hashes): void
    {
        $this->backupCodeHashes = $hashes;
    }
}
