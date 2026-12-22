<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\VerifyTwoFactorCode;
use SpeedPuzzling\Web\Value\TwoFactorFailure;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A typed code with its limit - at sign-in and before a change in the settings alike, so neither is a way around the other
 */
final readonly class CheckTwoFactorCode
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private RateLimiterFactoryInterface $twoFactorLimiter,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Null = right (and used up)
     */
    public function check(string $userId, #[\SensitiveParameter] string $code): null|TwoFactorFailure
    {
        if (trim($code) === '') {
            return TwoFactorFailure::Empty;
        }

        $attempts = $this->twoFactorLimiter->create($userId);
        $limit = $attempts->consume();

        if ($limit->isAccepted() === false) {
            return TwoFactorFailure::TooMany;
        }

        $passed = $this->messageBus->dispatch(new VerifyTwoFactorCode($userId, $code))->last(HandledStamp::class)?->getResult();

        if ($passed === true) {
            $attempts->reset();

            return null;
        }

        if ($limit->getRemainingTokens() === 0) {
            // Whoever tries has the password (or the mailbox) already
            $this->logger->warning('Many wrong two-factor codes for an account.', ['user_id' => $userId]);
        }

        return TwoFactorFailure::Wrong;
    }
}
