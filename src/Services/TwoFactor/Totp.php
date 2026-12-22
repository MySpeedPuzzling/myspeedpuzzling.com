<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\TwoFactor;

use SensitiveParameter;

/**
 * The 6-digit codes of an authenticator app: RFC 6238 with what every such app defaults to - SHA-1, 6 digits, a new
 * code every 30 seconds.
 */
final class Totp
{
    private const int STEP_SECONDS = 30;
    private const int DIGITS = 6;
    private const int SECRET_BYTES = 20;
    // A code typed just as it changed, or a phone clock slightly off
    private const int STEPS_AROUND = 1;
    private const string BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * In base32, as the apps take it
     */
    public static function newSecret(): string
    {
        return self::base32(random_bytes(self::SECRET_BYTES));
    }

    public static function base32(#[SensitiveParameter] string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';

        foreach (str_split($bits, 5) as $chunk) {
            $encoded .= self::BASE32[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $encoded;
    }

    public static function code(#[SensitiveParameter] string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::fromBase32($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $number = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($number % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function stepAt(int $timestamp): int
    {
        return intdiv($timestamp, self::STEP_SECONDS);
    }

    /**
     * The step the code belongs to, null = wrong, or not newer than the last accepted one
     */
    public static function matchingStep(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, int $timestamp, int $lastUsedStep): null|int
    {
        $now = self::stepAt($timestamp);

        for ($step = $now - self::STEPS_AROUND; $step <= $now + self::STEPS_AROUND; $step++) {
            if ($step > $lastUsedStep && hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * $issuer is the site's domain: Apple's Passwords suggests the login to keep the code with by it, and only a code kept
     * with the site's login is offered above the keyboard. $service is the name people see.
     */
    public static function setupUrl(#[SensitiveParameter] string $secret, string $account, string $service, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s',
            rawurlencode($service),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
        );
    }

    private static function fromBase32(#[SensitiveParameter] string $secret): string
    {
        $bits = '';

        foreach (str_split($secret) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::BASE32, $character)), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';

        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $bytes .= chr((int) bindec($byte) & 0xFF);
            }
        }

        return $bytes;
    }
}
