<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SensitiveParameter;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\ConfirmEmailWithCode;
use SpeedPuzzling\Web\Value\EmailConfirmationFailure;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A typed confirmation code with its limit. A confirmed address is worth guessing for: a sign-in with Google goes into
 * the account that has the same confirmed address (SocialAccountResolver), so nobody may confirm somebody else's. Ten
 * tries a day per account and address against two right codes out of a million; the link in the e-mail still works after.
 */
readonly final class CheckEmailConfirmationCode
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private RateLimiterFactoryInterface $emailConfirmationCodeLimiter,
    ) {
    }

    /**
     * Null = right, the address is confirmed
     */
    public function check(UserAccount $userAccount, #[SensitiveParameter] string $typed): null|EmailConfirmationFailure
    {
        $code = SignInCodeHasher::normalize($typed);

        if ($code === null) {
            return EmailConfirmationFailure::Malformed;
        }

        $attempts = $this->emailConfirmationCodeLimiter->create($userAccount->userId . '|' . $userAccount->email);

        if ($attempts->consume()->isAccepted() === false) {
            return EmailConfirmationFailure::TooMany;
        }

        $confirmed = $this->messageBus->dispatch(new ConfirmEmailWithCode($userAccount->userId, $code))->last(HandledStamp::class)?->getResult();

        if ($confirmed !== true) {
            return EmailConfirmationFailure::Wrong;
        }

        $attempts->reset();

        return null;
    }
}
