<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps a copy of the database (a backup) from being enough: the authenticator secret is encrypted, the backup codes
 * are keyed hashes, both with keys made of APP_SECRET. A new APP_SECRET therefore ends every set-up two-factor -
 * `myspeedpuzzling:two-factor:reset` lets its owner set it up again.
 */
final readonly class TwoFactorCrypto
{
    private const int BACKUP_CODES = 10;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        #[SensitiveParameter]
        private string $appSecret,
    ) {
    }

    public function encrypt(#[SensitiveParameter] string $secret): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($secret, $nonce, $this->key('secret')));
    }

    /**
     * Null = encrypted with another APP_SECRET
     */
    public function decrypt(string $encrypted): null|string
    {
        $bytes = base64_decode($encrypted, true);

        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $secret = sodium_crypto_secretbox_open(
            substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key('secret'),
        );

        return $secret === false ? null : $secret;
    }

    /**
     * Shown once, 50 random bits each
     *
     * @return list<string>
     */
    public function newBackupCodes(): array
    {
        $codes = [];

        for ($index = 0; $index < self::BACKUP_CODES; $index++) {
            $characters = strtolower(substr(Totp::base32(random_bytes(7)), 0, 10));
            $codes[] = substr($characters, 0, 5) . '-' . substr($characters, 5);
        }

        return $codes;
    }

    public function hashBackupCode(#[SensitiveParameter] string $code): string
    {
        $typed = (string) preg_replace('/[^a-z2-7]/', '', strtolower($code));

        return hash_hmac('sha256', $typed, $this->key('backup-code'));
    }

    /**
     * @param list<string> $codes
     *
     * @return list<string>
     */
    public function hashBackupCodes(#[SensitiveParameter] array $codes): array
    {
        return array_map($this->hashBackupCode(...), $codes);
    }

    public function signDevice(string $twoFactorId, int $expiresAt): string
    {
        return hash_hmac('sha256', $twoFactorId . '|' . $expiresAt, $this->key('device'));
    }

    public function signSocialSignIn(string $twoFactorId, int $signOutGeneration): string
    {
        return hash_hmac('sha256', $twoFactorId . '|' . $signOutGeneration, $this->key('social-sign-in'));
    }

    private function key(string $purpose): string
    {
        // The name is older than two-factor for everybody - changing it would end every one set up
        return hash_hmac('sha256', 'admin-two-factor|' . $purpose, $this->appSecret, true);
    }
}
