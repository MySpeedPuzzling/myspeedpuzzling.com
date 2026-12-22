<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Exceptions\TwoFactorAlreadySetUp;
use SpeedPuzzling\Web\Exceptions\CurrentPasswordDoesNotMatch;
use SpeedPuzzling\Web\Exceptions\UserAccountNotFound;
use SpeedPuzzling\Web\Message\EnableTwoFactor;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\TwoFactorChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCrypto;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsMessageHandler]
final readonly class EnableTwoFactorHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private TwoFactorRepository $twoFactorRepository,
        private TwoFactorCrypto $crypto,
        private AuthAuditRecorder $authAuditRecorder,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private UserPasswordHasherInterface $passwordHasher,
        private PlayerRepository $playerRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return null|list<string> the backup codes, to be shown once - null = the code was wrong, nothing is set up
     *
     * @throws UserAccountNotFound
     * @throws CurrentPasswordDoesNotMatch
     * @throws TwoFactorAlreadySetUp
     */
    public function __invoke(EnableTwoFactor $message): null|array
    {
        $userAccount = $this->userAccountRepository->findByUserId($message->userId) ?? throw new UserAccountNotFound();

        // Never over a working one: a stolen session would otherwise bring its own authenticator
        if ($this->twoFactorRepository->findByUserId($message->userId) !== null) {
            throw new TwoFactorAlreadySetUp();
        }

        // A session left open somewhere is not enough to lock the owner out. A social-only account has nothing to ask for -
        // its owner gets the e-mail
        if ($userAccount->password !== null && $this->passwordHasher->isPasswordValid($userAccount, $message->currentPassword) === false) {
            throw new CurrentPasswordDoesNotMatch();
        }

        $now = $this->clock->now();
        $step = Totp::matchingStep($message->secret, $message->code, $now->getTimestamp(), 0);

        if ($step === null) {
            return null;
        }

        $backupCodes = $this->crypto->newBackupCodes();

        $this->twoFactorRepository->save(new TwoFactor(
            Uuid::uuid7(),
            $userAccount,
            $this->crypto->encrypt($message->secret),
            $this->crypto->hashBackupCodes($backupCodes),
            $now,
            $step,
        ));

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::TwoFactorEnabled,
            userId: $message->userId,
        ));

        $this->messageBus->dispatch(new TwoFactorChanged($message->userId, enabled: true));

        if ($this->playerRepository->findByUserId($message->userId)?->isAdmin === true) {
            // A warning = a Sentry mail: whoever did not do this must hear about it
            $this->logger->warning('An admin set up two-factor sign-in.', ['user_id' => $message->userId]);
        }

        return $backupCodes;
    }
}
