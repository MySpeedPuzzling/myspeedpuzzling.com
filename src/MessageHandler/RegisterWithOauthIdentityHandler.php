<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OauthIdentity;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\OauthIdentityAlreadyLinked;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\RegisterWithOauthIdentity;
use SpeedPuzzling\Web\Repository\AccountEmailChangeRepository;
use SpeedPuzzling\Web\Repository\OauthIdentityRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Services\GenerateUniquePlayerCode;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Social registration (rule 4): account + player + identity row in one
 * transaction, mirroring RegisterUserHandler. The account is a native
 * `msp|<uuid7>` account with a NULL password - provenance lives only in
 * oauth_identity, and the email+password door opens the moment the user sets
 * a password (settings, or the password-reset flow since the email is
 * provider-verified).
 */
#[AsMessageHandler]
final readonly class RegisterWithOauthIdentityHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private AccountEmailChangeRepository $accountEmailChangeRepository,
        private PlayerRepository $playerRepository,
        private OauthIdentityRepository $oauthIdentityRepository,
        private GenerateUniquePlayerCode $generateUniquePlayerCode,
        private ClockInterface $clock,
        private AuthAuditRecorder $authAuditRecorder,
    ) {
    }

    /**
     * @return string the new account's user_id - the caller logs the user in with it
     *
     * @throws EmailAlreadyRegistered
     * @throws OauthIdentityAlreadyLinked
     * @throws CouldNotGenerateUniqueCode
     */
    public function __invoke(RegisterWithOauthIdentity $message): string
    {
        if ($this->oauthIdentityRepository->findByProviderUserId($message->provider, $message->providerUserId) !== null) {
            throw new OauthIdentityAlreadyLinked();
        }

        $email = UserAccount::canonicalizeEmail($message->email);

        $now = $this->clock->now();

        if (
            $this->userAccountRepository->findByEmail($email) !== null
            // An address the provider confirmed is the owner's own: nobody takes it from them
            || ($message->emailVerified === false && $this->accountEmailChangeRepository->isHeldForAnotherAccount($email, $now))
        ) {
            throw new EmailAlreadyRegistered();
        }

        $userId = 'msp|' . Uuid::uuid7()->toString();

        $userAccount = new UserAccount(
            Uuid::uuid7(),
            $userId,
            $email,
            $now,
        );

        if ($message->emailVerified) {
            $userAccount->markEmailVerified($now);
        } else {
            $userAccount->expectEmailConfirmation();
        }

        $this->userAccountRepository->save($userAccount);

        $player = new Player(
            Uuid::uuid7(),
            $this->generateUniquePlayerCode->generate(),
            $userId,
            $message->name,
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

        $oauthIdentity = new OauthIdentity(
            id: Uuid::uuid7(),
            userAccount: $userAccount,
            provider: $message->provider,
            providerUserId: $message->providerUserId,
            emailAtLink: $email,
            linkedAt: $now,
            // Registering through the provider IS this identity's first use
            lastUsedAt: $now,
        );
        $oauthIdentity->rememberAppleRefreshToken($message->appleRefreshToken);
        $this->oauthIdentityRepository->save($oauthIdentity);

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::OauthRegistration,
            userAccountId: $userAccount->id->toString(),
            userId: $userId,
            email: $email,
            authenticator: $message->provider->authenticatorLabel(),
            // The record of what was agreed to at registration (its time is the row's)
            metadata: ['terms' => $message->termsAccepted, 'newsletter' => $message->newsletter],
        ));

        return $userId;
    }
}
