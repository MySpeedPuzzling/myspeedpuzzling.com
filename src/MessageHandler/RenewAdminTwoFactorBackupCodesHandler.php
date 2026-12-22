<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RenewAdminTwoFactorBackupCodes;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCrypto;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RenewAdminTwoFactorBackupCodesHandler
{
    public function __construct(
        private AdminTwoFactorRepository $adminTwoFactorRepository,
        private AdminTwoFactorCrypto $crypto,
    ) {
    }

    /**
     * @return list<string> the new ones, to be shown once - the old ones stop working
     */
    public function __invoke(RenewAdminTwoFactorBackupCodes $message): array
    {
        $twoFactor = $this->adminTwoFactorRepository->findByUserIdForUpdate($message->userId);

        if ($twoFactor === null) {
            return [];
        }

        $backupCodes = $this->crypto->newBackupCodes();
        $twoFactor->replaceBackupCodes($this->crypto->hashBackupCodes($backupCodes));

        return $backupCodes;
    }
}
