<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MonthRecap;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Addresses of the month recap's pictures on this site (MonthRecapPictureController). A month has up to a hundred of them, so
 * none asks the database again: the address carries a proof that this server gave this picture to this player.
 */
readonly final class MonthRecapPictures
{
    public const string PROOF_PATTERN = '[0-9a-f]{32}';

    /** The address's word => the image proxy's preset: 400 px for walls and letters, 1200 px for a page with few pictures */
    public const array PRESETS = ['small' => 'puzzle_medium', 'large' => 'puzzle_large'];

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
        $address = fn (string $size): string => $this->urlGenerator->generate('month_recap_picture', [
            'size' => $size,
            'proof' => $this->proofOf($path, $playerId),
            'path' => ltrim($path, '/'),
        ]);

        return ['small' => $address('small'), 'large' => $address('large')];
    }

    public function isProven(string $proof, string $path, string $playerId): bool
    {
        return hash_equals($this->proofOf($path, $playerId), $proof);
    }

    private function proofOf(string $path, string $playerId): string
    {
        return substr(hash_hmac('sha256', implode('|', ['month-recap-picture', strtolower($playerId), ltrim($path, '/')]), $this->kernelSecret), 0, 32);
    }
}
