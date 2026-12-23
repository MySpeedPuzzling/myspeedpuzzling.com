<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\VerifyTwoFactorCode;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCrypto;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * True = a fresh code of the authenticator app, or a backup code not used before (used up by this)
 */
#[AsMessageHandler]
final readonly class VerifyTwoFactorCodeHandler
{
    public function __construct(
        private TwoFactorRepository $twoFactorRepository,
        private TwoFactorCrypto $crypto,
        private AuthAuditRecorder $authAuditRecorder,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(VerifyTwoFactorCode $message): bool
    {
        $twoFactor = $this->twoFactorRepository->findByUserIdForUpdate($message->userId);

        if ($twoFactor === null) {
            return false;
        }

        $passed = $this->isRight($twoFactor, $message->code);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: $passed ? AuthAuditEventType::TwoFactorPassed : AuthAuditEventType::TwoFactorFailed,
            userId: $message->userId,
        ));

        return $passed;
    }

    private function isRight(TwoFactor $twoFactor, #[\SensitiveParameter] string $typed): bool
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
