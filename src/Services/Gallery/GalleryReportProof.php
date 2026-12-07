<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lets a report reach a `link` gallery by its id without carrying its share token (docs/features/galleries.md §4.3):
 * the gallery page renders the proof into its "Report gallery" link, the report form checks it. Knowing the uuid alone
 * never opens the form, and a reset of the link (a new token) closes it too. A short HMAC of APP_SECRET - not a secret
 * to keep, only one nobody can make up.
 */
readonly final class GalleryReportProof
{
    private const int LENGTH = 16;

    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    public function of(string $galleryId, string $shareToken): string
    {
        return substr(hash_hmac('sha256', 'gallery-report|' . strtolower($galleryId) . '|' . $shareToken, $this->secret), 0, self::LENGTH);
    }

    public function isValid(string $proof, string $galleryId, string $shareToken): bool
    {
        return hash_equals($this->of($galleryId, $shareToken), $proof);
    }
}
