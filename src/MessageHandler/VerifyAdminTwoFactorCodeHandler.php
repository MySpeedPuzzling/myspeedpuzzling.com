<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\AdminTwoFactor;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\VerifyAdminTwoFactorCode;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCrypto;
use SpeedPuzzling\Web\Services\AdminTwoFactor\Totp;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * True = a fresh code of the authenticator app, or a backup code not used before (used up by this)
 */
#[AsMessageHandler]
final readonly class VerifyAdminTwoFactorCodeHandler
{
    public function __construct(
        private AdminTwoFactorRepository $adminTwoFactorRepository,
        private AdminTwoFactorCrypto $crypto,
        private AuthAuditRecorder $authAuditRecorder,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(VerifyAdminTwoFactorCode $message): bool
    {
        $twoFactor = $this->adminTwoFactorRepository->findByUserIdForUpdate($message->userId);

        if ($twoFactor === null) {
            return false;
        }

        $passed = $this->isRight($twoFactor, $message->code);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: $passed ? AuthAuditEventType::AdminTwoFactorPassed : AuthAuditEventType::AdminTwoFactorFailed,
            userId: $message->userId,
        ));

        return $passed;
    }

    private function isRight(AdminTwoFactor $twoFactor, #[\SensitiveParameter] string $typed): bool
    {
        $digits = (string) preg_replace('/\s+/', '', $typed);

        if (preg_match('/^\d{6}$/D', $digits) !== 1) {
            return $twoFactor->useBackupCode($this->crypto->hashBackupCode($typed));
        }

        $secret = $this->crypto->decrypt($twoFactor->encryptedSecret);
        $step = $secret === null
            ? null
            : Totp::matchingStep($secret, $digits, $this->clock->now()->getTimestamp(), $twoFactor->lastUsedStep);

        if ($step === null) {
            return false;
        }

        $twoFactor->codeUsed($step);

        return true;
    }
}
