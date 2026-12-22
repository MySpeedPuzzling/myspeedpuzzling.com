<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RenewTwoFactorBackupCodes;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCrypto;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RenewTwoFactorBackupCodesHandler
{
    public function __construct(
        private TwoFactorRepository $twoFactorRepository,
        private TwoFactorCrypto $crypto,
    ) {
    }

    /**
     * @return list<string> the new ones, to be shown once - the old ones stop working
     */
    public function __invoke(RenewTwoFactorBackupCodes $message): array
    {
        $twoFactor = $this->twoFactorRepository->findByUserIdForUpdate($message->userId);

        if ($twoFactor === null) {
            return [];
        }

        $backupCodes = $this->crypto->newBackupCodes();
        $twoFactor->replaceBackupCodes($this->crypto->hashBackupCodes($backupCodes));

        return $backupCodes;
    }
}
