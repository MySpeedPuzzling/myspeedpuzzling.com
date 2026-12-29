<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use SpeedPuzzling\Web\Entity\UserAccount;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The 6-digit code beside the link of the confirmation e-mail (docs/features/email-confirmation.md). Worked out like the
 * link's signature (EmailVerificationTokenSigner): nothing is stored, it belongs to one account and one address, and it
 * dies the moment the address changes.
 *
 * One code per account, address and day. The day's and the day before's are right, so a code lives at least as long as the
 * link (24 h) and at most 48 h - and a mail that comes late still carries the code of the one asked for after it.
 * Two right codes out of a million; the tries are counted in CheckEmailConfirmationCode.
 */
readonly final class EmailConfirmationCode
{
    private const int STEP_SECONDS = 86_400;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        private string $secret,
        private ClockInterface $clock,
    ) {
    }

    public function current(UserAccount $userAccount): string
    {
        return $this->ofStep($userAccount, self::step($this->clock->now()));
    }

    public function matches(UserAccount $userAccount, #[SensitiveParameter] string $code): bool
    {
        $step = self::step($this->clock->now());

        return hash_equals($this->ofStep($userAccount, $step), $code)
            || hash_equals($this->ofStep($userAccount, $step - 1), $code);
    }

    private function ofStep(UserAccount $userAccount, int $step): string
    {
        $hash = hash_hmac('sha256', implode("\n", ['email-confirmation-code', (string) $step, $userAccount->userId, $userAccount->email]), $this->secret);

        // 60 bits: a positive integer everywhere, and the remainder's bias is nothing
        return str_pad((string) (hexdec(substr($hash, 0, 15)) % 10 ** SignInCodeHasher::LENGTH), SignInCodeHasher::LENGTH, '0', STR_PAD_LEFT);
    }

    private static function step(DateTimeImmutable $now): int
    {
        return intdiv($now->getTimestamp(), self::STEP_SECONDS);
    }
}
