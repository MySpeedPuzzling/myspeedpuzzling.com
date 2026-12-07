<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SensitiveParameter;
use SpeedPuzzling\Web\Exceptions\InvalidAccountDeletionToken;

/**
 * The e-mailed "delete my account" token: 64 hex chars, selector + verifier
 * (mirrors PasswordResetToken; see AccountDeletionRequest for why it is split).
 */
final readonly class AccountDeletionToken
{
    private const int SELECTOR_HEX_LENGTH = 32;
    private const int VERIFIER_HEX_LENGTH = 32;

    /** The token's length in the e-mailed link (lower-case hex) - NativeAppLinks matches the link by it */
    public const int LENGTH = self::SELECTOR_HEX_LENGTH + self::VERIFIER_HEX_LENGTH;

    private function __construct(
        public string $selector,
        #[SensitiveParameter]
        public string $verifier,
    ) {
    }

    public static function generate(): self
    {
        return new self(
            bin2hex(random_bytes(self::SELECTOR_HEX_LENGTH / 2)),
            bin2hex(random_bytes(self::VERIFIER_HEX_LENGTH / 2)),
        );
    }

    /**
     * @throws InvalidAccountDeletionToken
     */
    public static function fromString(#[SensitiveParameter] string $token): self
    {
        if (preg_match('/^[0-9a-f]{' . self::LENGTH . '}$/', $token) !== 1) {
            throw new InvalidAccountDeletionToken();
        }

        return new self(
            substr($token, 0, self::SELECTOR_HEX_LENGTH),
            substr($token, self::SELECTOR_HEX_LENGTH),
        );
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
