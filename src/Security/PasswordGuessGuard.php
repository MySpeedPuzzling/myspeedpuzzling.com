<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Value\StoreReviewAccount;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Slow and spread-out password guessing (docs/features/auth-hardening/README.md "Password guessing"): what the
 * per-minute limits of LoginFormAuthenticator let through. Counts WRONG passwords only, per typed address from anywhere
 * and per IP (of IPv6 its /64), an hour and a day each.
 *
 * A used-up counter locks nobody out - a stranger could otherwise lock any player out by typing their address. It asks
 * for the Turnstile check in front of the next password. An unknown address counts and is asked the same way, so the
 * check never tells whether an account exists.
 */
final readonly class PasswordGuessGuard
{
    public function __construct(
        private RateLimiterFactoryInterface $loginWrongAccountHourLimiter,
        private RateLimiterFactoryInterface $loginWrongAccountDayLimiter,
        private RateLimiterFactoryInterface $loginWrongIpHourLimiter,
        private RateLimiterFactoryInterface $loginWrongIpDayLimiter,
        private RateLimiterFactoryInterface $loginWrongWarningLimiter,
        private LoggerInterface $logger,
    ) {
    }

    public function needsCheck(string $email, null|string $clientIp): bool
    {
        if (StoreReviewAccount::is($email)) {
            return false;
        }

        foreach ($this->counters($email, $clientIp) as $counter) {
            if ($counter->consume(0)->getRemainingTokens() <= 0) {
                return true;
            }
        }

        return false;
    }

    public function wrongPassword(string $email, null|string $clientIp): void
    {
        // Google Play's test robot types hundreds of wrong passwords a day into these: a reviewer with the right one
        // must not meet the check for it. Their passwords are long random strings
        if (StoreReviewAccount::is($email)) {
            return;
        }

        foreach ($this->counters($email, $clientIp) as $name => $counter) {
            $limit = $counter->consume();

            // At most once per window: the attempt that used it up. Goes to Sentry, so no address and no IP - who it was
            // about is in auth_audit_log
            if ($limit->isAccepted() && $limit->getRemainingTokens() === 0 && $this->loginWrongWarningLimiter->create('site')->consume()->isAccepted()) {
                $this->logger->warning('Many wrong passwords - the login form now asks for the Turnstile check.', [
                    'counter' => $name,
                ]);
            }
        }
    }

    /**
     * @return array<string, LimiterInterface>
     */
    private function counters(string $email, null|string $clientIp): array
    {
        $account = UserAccount::canonicalizeEmail($email);
        $address = $clientIp === null || filter_var($clientIp, FILTER_VALIDATE_IP) === false
            ? 'unknown'
            : IpUtils::anonymize($clientIp, 0, 8);

        return [
            'account_hour' => $this->loginWrongAccountHourLimiter->create($account),
            'account_day' => $this->loginWrongAccountDayLimiter->create($account),
            'ip_hour' => $this->loginWrongIpHourLimiter->create($address),
            'ip_day' => $this->loginWrongIpDayLimiter->create($address),
        ];
    }
}
