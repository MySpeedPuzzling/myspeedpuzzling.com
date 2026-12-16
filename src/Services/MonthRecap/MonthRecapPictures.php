<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MonthRecap;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Addresses of the month recap's pictures on this site (MonthRecapPictureController). A month has up to a hundred of them, so
 * none asks the database again: the address is the stored path itself, encrypted and bound to the player it was given to.
 *
 * - **Nothing to read in it**: a photo's path carries the id of the player who uploaded it, and a teammate is never named.
 * - **It always ends in `.jpg`**, whatever the stored file is: the server's crawler protection (CrowdSec
 *   `http-crawl-non_statics`) bans an IP address after some forty different addresses without a static file's ending.
 * - **The same picture has the same address every time**, so the browser keeps it: the initialization vector is the keyed
 *   hash of what is encrypted (a synthetic IV, as in AES-SIV), which is also what proves the address when it comes back.
 */
readonly final class MonthRecapPictures
{
    public const string KEY_PATTERN = '[A-Za-z0-9_-]{24,1000}';

    /** The address's word => the image proxy's preset: 400 px for walls and letters, 1200 px for a page with few pictures */
    public const array PRESETS = ['small' => 'puzzle_medium', 'large' => 'puzzle_large'];

    private const string CIPHER = 'aes-256-ctr';

    private const int IV_BYTES = 16;

    public function __construct(
        private string $kernelSecret,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array{small: string, large: string}
     */
    public function addressesOf(string $path, string $playerId): array
    {
        $key = $this->keyOf(ltrim($path, '/'), $playerId);
        $address = fn (string $size): string => $this->urlGenerator->generate('month_recap_picture', ['size' => $size, 'key' => $key]);

        return ['small' => $address('small'), 'large' => $address('large')];
    }

    /**
     * The stored path behind an address, null when this server did not give it to this player
     */
    public function pathOf(string $key, string $playerId): null|string
    {
        $bytes = base64_decode(strtr($key, '-_', '+/'), true);

        if ($bytes === false || strlen($bytes) <= self::IV_BYTES) {
            return null;
        }

        $iv = substr($bytes, 0, self::IV_BYTES);
        $path = openssl_decrypt(substr($bytes, self::IV_BYTES), self::CIPHER, $this->secret('encrypt'), OPENSSL_RAW_DATA, $iv);

        return $path !== false && hash_equals($this->ivOf($path, $playerId), $iv) ? $path : null;
    }

    private function keyOf(string $path, string $playerId): string
    {
        $iv = $this->ivOf($path, $playerId);
        $encrypted = openssl_encrypt($path, self::CIPHER, $this->secret('encrypt'), OPENSSL_RAW_DATA, $iv);

        return rtrim(strtr(base64_encode($iv . $encrypted), '+/', '-_'), '=');
    }

    private function ivOf(string $path, string $playerId): string
    {
        return substr(hash_hmac('sha256', strtolower($playerId) . '|' . $path, $this->secret('prove'), true), 0, self::IV_BYTES);
    }

    /**
     * A key of its own for each use, none of them the application's secret itself
     */
    private function secret(string $use): string
    {
        return hash_hmac('sha256', 'month-recap-picture|' . $use, $this->kernelSecret, true);
    }
}
