<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\AccountEmailChange;
use SpeedPuzzling\Web\Entity\ResetPasswordRequest;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\EmailChangeUndoTokenExpired;
use SpeedPuzzling\Web\Exceptions\InvalidEmailChangeUndoToken;
use SpeedPuzzling\Web\Message\RecordAuthAuditEvent;
use SpeedPuzzling\Web\Message\RevokeOAuth2Consent;
use SpeedPuzzling\Web\Message\RevokePersonalAccessToken;
use SpeedPuzzling\Web\Message\RevokeRememberMeCookies;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\Message\UndoEmailChange;
use SpeedPuzzling\Web\Repository\AccountDeletionRequestRepository;
use SpeedPuzzling\Web\Repository\AccountEmailChangeRepository;
use SpeedPuzzling\Web\Repository\LoginLinkRequestRepository;
use SpeedPuzzling\Web\Repository\OAuth2UserConsentRepository;
use SpeedPuzzling\Web\Repository\OauthIdentityRepository;
use SpeedPuzzling\Web\Repository\PersonalAccessTokenRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ResetPasswordRequestRepository;
use SpeedPuzzling\Web\Repository\TwoFactorRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Results\EmailChangeUndone;
use SpeedPuzzling\Web\Security\OAuth2User;
use SpeedPuzzling\Web\Services\AuthAuditRecorder;
use SpeedPuzzling\Web\Services\Push\PushDeviceRevocation;
use SpeedPuzzling\Web\Services\ValidateEmailChangeUndoToken;
use SpeedPuzzling\Web\Value\AuthAuditEventType;
use SpeedPuzzling\Web\Value\PasswordResetToken;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * "Wasn't you? Put my address back" (docs/features/auth-hardening/email-change-notice.md). Somebody else was in the account,
 * so putting the address back is not enough: every way in they may hold ends here, or they would do it again.
 */
#[AsMessageHandler]
final readonly class UndoEmailChangeHandler
{
    public function __construct(
        private ValidateEmailChangeUndoToken $validateEmailChangeUndoToken,
        private UserAccountRepository $userAccountRepository,
        private PlayerRepository $playerRepository,
        private AccountEmailChangeRepository $accountEmailChangeRepository,
        private ResetPasswordRequestRepository $resetPasswordRequestRepository,
        private LoginLinkRequestRepository $loginLinkRequestRepository,
        private AccountDeletionRequestRepository $accountDeletionRequestRepository,
        private OauthIdentityRepository $oauthIdentityRepository,
        private TwoFactorRepository $twoFactorRepository,
        private PersonalAccessTokenRepository $personalAccessTokenRepository,
        private OAuth2UserConsentRepository $oauth2UserConsentRepository,
        private CredentialsRevokerInterface $credentialsRevoker,
        private PushDeviceRevocation $pushDeviceRevocation,
        private UserPasswordHasherInterface $passwordHasher,
        private AuthAuditRecorder $authAuditRecorder,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws InvalidEmailChangeUndoToken
     * @throws EmailChangeUndoTokenExpired
     * @throws EmailAlreadyRegistered
     */
    public function __invoke(UndoEmailChange $message): EmailChangeUndone
    {
        $change = $this->validateEmailChangeUndoToken->validate($message->token);
        $userAccount = $change->userAccount;
        $holder = $this->userAccountRepository->findByEmail($change->previousEmail);

        if ($holder !== null && $holder !== $userAccount) {
            throw new EmailAlreadyRegistered();
        }

        $now = $this->clock->now();
        $replacedEmail = $userAccount->email;
        $replacedEmailWasConfirmed = $userAccount->emailVerifiedAt !== null;

        $userAccount->putEmailBack($change->previousEmail, $now);
        $userAccount->signOutEverywhere();
        $this->messageBus->dispatch(new RevokeRememberMeCookies($userAccount->userId));
        $this->pushDeviceRevocation->forgetAllPhonesOf($userAccount->userId);

        // Links and codes that wait in the other mailbox
        $this->accountEmailChangeRepository->removeSince($change);
        $this->resetPasswordRequestRepository->removeAllForUserAccount($userAccount);
        $this->loginLinkRequestRepository->removeAllForUserAccount($userAccount);
        $this->accountDeletionRequestRepository->removeAllForUserAccount($userAccount);

        $socialSignInsLeft = $this->removeWaysInAddedAround($change);
        $passwordResetToken = null;

        // An account that signs in with Google, Apple… only stays as it was
        if ($userAccount->password !== null || $socialSignInsLeft === 0) {
            $passwordResetToken = $this->replacePassword($userAccount, $now);
        }

        $this->authAuditRecorder->record(new RecordAuthAuditEvent(
            eventType: AuthAuditEventType::EmailChangeUndone,
            userId: $userAccount->userId,
            email: $userAccount->email,
            metadata: ['replaced_email' => $replacedEmail],
        ));

        // The other side hears about it, without a link of its own: from here on a person decides
        if ($replacedEmailWasConfirmed && $replacedEmail !== $userAccount->email) {
            $this->messageBus->dispatch(
                new SendEmailChangeNotice(
                    userId: $userAccount->userId,
                    previousEmail: $replacedEmail,
                    newEmail: $userAccount->email,
                    changedAt: $now,
                    undoToken: null,
                ),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        // Rare and serious: either an account was taken over, or an old mailbox took one back
        $this->logger->warning('An account got its previous e-mail address back - somebody else had changed it.', [
            'user_id' => $userAccount->userId,
        ]);

        return new EmailChangeUndone($userAccount->email, $passwordResetToken);
    }

    /**
     * @return int how many social sign-ins stay
     */
    private function removeWaysInAddedAround(AccountEmailChange $change): int
    {
        $userAccount = $change->userAccount;
        $since = $change->suspectSince();
        $left = 0;

        foreach ($this->oauthIdentityRepository->findAllForUserAccount($userAccount) as $identity) {
            // Its e-mail address proves nothing (emailAtLink may be one the provider never checked). The owner's own Google or
            // Apple connects again by itself at the next sign-in, the address is confirmed.
            if ($identity->linkedAt < $since) {
                $left++;

                continue;
            }

            $this->oauthIdentityRepository->remove($identity);
            $this->authAuditRecorder->record(new RecordAuthAuditEvent(
                eventType: AuthAuditEventType::OauthIdentityUnlinked,
                userId: $userAccount->userId,
                authenticator: $identity->provider->authenticatorLabel(),
                metadata: ['provider' => $identity->provider->value],
            ));
        }

        $twoFactor = $this->twoFactorRepository->findByUserId($userAccount->userId);

        if ($twoFactor !== null && $twoFactor->enabledAt >= $since) {
            $this->twoFactorRepository->delete($twoFactor);
            $this->authAuditRecorder->record(new RecordAuthAuditEvent(
                eventType: AuthAuditEventType::TwoFactorReset,
                userId: $userAccount->userId,
            ));
        }

        $player = $this->playerRepository->findByUserId($userAccount->userId);

        if ($player === null) {
            return $left;
        }

        $playerId = $player->id->toString();

        // Connected apps are signed out like the devices, the older ones too: a token got since then under an older
        // permission looks like any other and renews itself for as long as it is used. The permission stays.
        $this->credentialsRevoker->revokeCredentialsForUser(new OAuth2User($player));

        foreach ($this->personalAccessTokenRepository->findActiveOfPlayer($playerId) as $token) {
            if ($token->createdAt >= $since) {
                $this->messageBus->dispatch(new RevokePersonalAccessToken(playerId: $playerId, tokenId: $token->id->toString()));
            }
        }

        foreach ($this->oauth2UserConsentRepository->findByPlayers([$playerId]) as $consent) {
            if ($consent->consentedAt >= $since) {
                $this->messageBus->dispatch(new RevokeOAuth2Consent(playerId: $playerId, consentId: $consent->id->toString()));
            }
        }

        return $left;
    }

    /**
     * Nobody knows the password in between: whoever closes the page now asks for a new one like after forgetting it
     */
    private function replacePassword(UserAccount $userAccount, DateTimeImmutable $now): PasswordResetToken
    {
        $userAccount->changePassword($this->passwordHasher->hashPassword($userAccount, bin2hex(random_bytes(32))));

        $token = PasswordResetToken::generate();
        $this->resetPasswordRequestRepository->save(new ResetPasswordRequest(
            Uuid::uuid7(),
            $userAccount,
            $token->selector,
            $token->hashedVerifier(),
            $now,
            $now->modify(ResetPasswordRequest::LIFETIME),
        ));

        return $token;
    }
}
