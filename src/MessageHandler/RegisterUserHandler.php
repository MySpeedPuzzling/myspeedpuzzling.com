<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Repository\AccountEmailChangeRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Services\GenerateUniquePlayerCode;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Registration (issue #147). Creates the account and the
 * player together - one transaction, one identity string - so a player row can
 * never exist without the credentials that reach it, or the other way round.
 */
#[AsMessageHandler]
final readonly class RegisterUserHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private AccountEmailChangeRepository $accountEmailChangeRepository,
        private PlayerRepository $playerRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private GenerateUniquePlayerCode $generateUniquePlayerCode,
        private ClockInterface $clock,
        private AuthAuditRecorder $authAuditRecorder,
    ) {
    }

    /**
     * @return string the new account's user_id - the caller logs the user in with it
     *
     * @throws EmailAlreadyRegistered
     * @throws CouldNotGenerateUniqueCode
     */
    public function __invoke(RegisterUser $message): string
    {
        $email = UserAccount::canonicalizeEmail($message->email);

        $now = $this->clock->now();

        if (
            $this->userAccountRepository->findByEmail($email) !== null
            || $this->accountEmailChangeRepository->isHeldForAnotherAccount($email, $now)
        ) {
            throw new EmailAlreadyRegistered();
        }

        $name = trim($message->name ?? '');
        // Provider-agnostic by design (README §Auth-method extensibility): the identity
        // string never encodes how the account signs in, so linking a social identity
        // later never touches the Player.userId seam.
        $userId = 'msp|' . Uuid::uuid7()->toString();

        $userAccount = new UserAccount(
            Uuid::uuid7(),
            $userId,
            $email,
            $now,
        );
        $userAccount->changePassword(
            $this->passwordHasher->hashPassword($userAccount, $message->plainPassword),
        );

        $userAccount->expectEmailConfirmation();
        $this->userAccountRepository->save($userAccount);

        $player = new Player(
            Uuid::uuid7(),
            $this->generateUniquePlayerCode->generate(),
            $userId,
            $name !== '' ? $name : null,
            $now,
        );

        if ($message->locale !== null) {
            $player->changeLocale($message->locale);
        }

        $player->changeNewsletterEnabled($message->newsletter);

        $timezone = TimezoneIdentifier::normalize($message->timezone);

        if ($timezone !== null) {
            $player->changeTimezone($timezone);
        }

        if ($message->device !== null) {
            $player->registeredOn($message->device);
        }

        $this->playerRepository->save($player);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::Registration,
            userAccountId: $userAccount->id->toString(),
            userId: $userId,
            email: $email,
            // The record of what was agreed to at registration (its time is the row's)
            metadata: ['terms' => $message->termsAccepted, 'newsletter' => $message->newsletter],
        ));

        return $userId;
    }
}
