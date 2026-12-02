<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Native\NativeTabController;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\EmailAlreadyRegistered;
use SpeedPuzzling\Web\Exceptions\NonUniquePlayerCode;
use SpeedPuzzling\Web\Message\CreateReviewAccount;
use SpeedPuzzling\Web\Message\GrantMembership;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\GenerateUniquePlayerCode;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\LifetimeMembership;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Creates a store review demo account the way registration does (account + player in one transaction, one identity
 * string), with the given password hash and the e-mail verified. The player is private - so it never appears in any
 * public list, global rankings included - opted out of the MSP Rating ladder and of every e-mail it can switch off.
 * The membership is an ordinary grant (GrantMembership): lifetime, already ended (the stores' "expired subscription"
 * path) or none (the free-trial path). Everything is checked before the first write.
 */
#[AsMessageHandler]
readonly final class CreateReviewAccountHandler
{
    public function __construct(
        private UserAccountRepository $userAccountRepository,
        private PlayerRepository $playerRepository,
        private GenerateUniquePlayerCode $generateUniquePlayerCode,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return string the new player's id
     *
     * @throws EmailAlreadyRegistered
     * @throws NonUniquePlayerCode
     */
    public function __invoke(CreateReviewAccount $message): string
    {
        $email = UserAccount::canonicalizeEmail($message->email);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Not an e-mail address.');
        }

        // A plain password piped by mistake must never become the stored "hash"
        if (password_get_info($message->passwordHash)['algo'] === null) {
            throw new \InvalidArgumentException('passwordHash is not a password hash - make it with security:hash-password.');
        }

        $name = trim($message->name);

        if ($name === '') {
            throw new \InvalidArgumentException('The name is empty.');
        }

        $code = strtolower(trim($message->code));

        if (preg_match('/^[a-z0-9]+$/', $code) !== 1) {
            throw new \InvalidArgumentException('The code must be letters and digits only.');
        }

        if (!in_array($message->locale, NativeTabController::LOCALES, true)) {
            throw new \InvalidArgumentException('Unknown locale.');
        }

        $country = CountryCode::fromCode($message->country);

        if ($message->country !== null && $country === null) {
            throw new \InvalidArgumentException('Unknown country code.');
        }

        if ($this->userAccountRepository->findByEmail($email) !== null) {
            throw new EmailAlreadyRegistered();
        }

        // The code is part of what the store reviewers are told - never silently another one
        if (!$this->generateUniquePlayerCode->isCodeAvailable($code, null)) {
            throw new NonUniquePlayerCode();
        }

        $now = $this->clock->now();
        $userId = 'msp|' . Uuid::uuid7()->toString();

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, $now);
        $userAccount->changePassword($message->passwordHash);
        $userAccount->markEmailVerified($now);
        $this->userAccountRepository->save($userAccount);

        $player = new Player(Uuid::uuid7(), $code, $userId, $name, $now);
        $player->changeLocale($message->locale);

        if ($country !== null) {
            $player->changeCountry($country);
        }

        // Out of every public place: private (masked in lists, never on a global ranking) and off the MSP Rating ladder
        $player->changeProfileVisibility(true);
        $player->changeRankingOptedOut(true);

        // No newsletter, no digest or "we miss you", no e-mail that a switch turns off
        $player->changeNewsletterEnabled(false);
        $player->changeContentDigestFrequency(ContentDigestFrequency::Off);
        $player->changeEmailNotificationsEnabled(false);
        $player->changeResultEmailsEnabled(false);
        $player->changeFeatureRequestEmails(FeatureRequestEmails::None);
        $player->changePartnerFinderEmails(false);
        $player->changeBorrowRequestEmails(false);
        $player->changeListingRequestEmails(false);
        $player->changeImportEmails(false);

        $this->playerRepository->save($player);

        if ($message->membershipEndsAt !== null) {
            $this->messageBus->dispatch(new GrantMembership(
                $player->id->toString(),
                LifetimeMembership::isLifetime($message->membershipEndsAt)
                    ? LifetimeMembership::grantedUntil()
                    : $message->membershipEndsAt,
            ));
        }

        return $player->id->toString();
    }
}
