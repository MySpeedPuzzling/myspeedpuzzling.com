<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SensitiveParameter;
use SpeedPuzzling\Web\Exceptions\InvalidEmailChangeUndoToken;

/**
 * The token of "Put my address back": 64 hex characters, selector + verifier (as PasswordResetToken)
 */
final readonly class EmailChangeUndoToken
{
    private const int SELECTOR_LENGTH = 32;
    private const int LENGTH = 64;

    private function __construct(
        public string $selector,
        #[SensitiveParameter]
        public string $verifier,
    ) {
    }

    public static function generate(): self
    {
        return self::fromString(bin2hex(random_bytes(self::LENGTH / 2)));
    }

    /**
     * @throws InvalidEmailChangeUndoToken
     */
    public static function fromString(#[SensitiveParameter] string $token): self
    {
        if (preg_match('/^[0-9a-f]{' . self::LENGTH . '}$/D', $token) !== 1) {
            throw new InvalidEmailChangeUndoToken();
        }

        return new self(substr($token, 0, self::SELECTOR_LENGTH), substr($token, self::SELECTOR_LENGTH));
    }

    public function toString(): string
    {
        return $this->selector . $this->verifier;
    }

    public function hashedVerifier(): string
    {
        return hash('sha256', $this->verifier);
    }
}
