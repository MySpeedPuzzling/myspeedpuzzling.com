<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The code that lets somebody into a stopwatch (docs/features/stopwatch.md "The join address"): 32 lower-case hex characters in
 * `/s/<code>`. Made from a random nonce of the stopwatch and the app's secret, so showing it again shows the same one, and the
 * database alone lets nobody in. Only its SHA-256 is stored
 */
readonly final class StopwatchJoinCode
{
    public const int VALID_MINUTES = 30;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        private string $secret,
    ) {
    }

    public static function newNonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function fromNonce(string $nonce): string
    {
        return substr(hash_hmac('sha256', 'stopwatch-join.' . $nonce, $this->secret), 0, 32);
    }

    public static function hashOf(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }

    public static function looksLikeOne(#[SensitiveParameter] string $code): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $code) === 1;
    }
}
