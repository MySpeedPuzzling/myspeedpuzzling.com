<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AdminTwoFactor;
use SpeedPuzzling\Web\Exceptions\AdminTwoFactorAlreadySetUp;
use SpeedPuzzling\Web\Exceptions\UserAccountNotFound;
use SpeedPuzzling\Web\Message\EnableAdminTwoFactor;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Repository\AdminTwoFactorRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\AdminTwoFactor\AdminTwoFactorCrypto;
use SpeedPuzzling\Web\Services\AdminTwoFactor\Totp;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class EnableAdminTwoFactorHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private AdminTwoFactorRepository $adminTwoFactorRepository,
        private AdminTwoFactorCrypto $crypto,
        private AuthAuditRecorder $authAuditRecorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return null|list<string> the backup codes, to be shown once - null = the code was wrong, nothing is set up
     *
     * @throws UserAccountNotFound
     * @throws AdminTwoFactorAlreadySetUp
     */
    public function __invoke(EnableAdminTwoFactor $message): null|array
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId) ?? throw new UserAccountNotFound();

        // Never over a working one: a stolen session would otherwise bring its own authenticator
        if ($this->adminTwoFactorRepository->findByUserId($message->userId) !== null) {
            throw new AdminTwoFactorAlreadySetUp();
        }

        $now = $this->clock->now();
        $step = Totp::matchingStep($message->secret, $message->code, $now->getTimestamp(), 0);

        if ($step === null) {
            return null;
        }

        $backupCodes = $this->crypto->newBackupCodes();

        $this->adminTwoFactorRepository->save(new AdminTwoFactor(
            Uuid::uuid7(),
            $userAccount,
            $this->crypto->encrypt($message->secret),
            $this->crypto->hashBackupCodes($backupCodes),
            $now,
            $step,
        ));

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::AdminTwoFactorEnabled,
            userId: $message->userId,
        ));

        // A warning = a Sentry mail: whoever did not do this must hear about it
        $this->logger->warning('An admin set up two-factor sign-in.', ['user_id' => $message->userId]);

        return $backupCodes;
    }
}
