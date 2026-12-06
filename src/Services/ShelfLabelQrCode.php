<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The QR on a shelf label (docs/features/collections/home-collection/README.md "Owner tools"): the absolute URL of the
 * owner's "Your copy" sheet of the collection item - only its owner gets anything there (anybody else: sign in / 404).
 *
 * Drawn from bacon's encoder as ONE path of horizontal runs (~6 ms, a third of the bytes of bacon's own SVG - a sheet of
 * 168 labels is one page of HTML), cached per URL like the name tags' codes: an item's URL never changes.
 */
final readonly class ShelfLabelQrCode
{
    private const int QUIET_ZONE = 2;
    private const int CACHE_SECONDS = 90 * 24 * 3600;

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private CacheInterface $nameTagQrCache,
    ) {
    }

    public function url(string $collectionItemId, string $locale): string
    {
        return $this->urlGenerator->generate('my_data_puzzle_row', [
            '_locale' => $locale,
            'itemId' => $collectionItemId,
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * An <svg> element for embedding in the page, scaled by CSS.
     */
    public function svg(string $url): string
    {
        return $this->nameTagQrCache->get('shelf_label_qr_' . sha1($url), static function (ItemInterface $item) use ($url): string {
            $item->expiresAfter(self::CACHE_SECONDS);

            return self::draw($url);
        });
    }

    public static function draw(string $url): string
    {
        $matrix = Encoder::encode($url, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $width = $matrix->getWidth();
        $size = $width + 2 * self::QUIET_ZONE;
        $path = '';

        for ($y = 0; $y < $width; $y++) {
            $x = 0;

            while ($x < $width) {
                if ($matrix->get($x, $y) !== 1) {
                    $x++;

                    continue;
                }

                $start = $x;

                while ($x < $width && $matrix->get($x, $y) === 1) {
                    $x++;
                }

                $path .= 'M' . ($start + self::QUIET_ZONE) . ' ' . ($y + self::QUIET_ZONE) . 'h' . ($x - $start) . 'v1h-' . ($x - $start) . 'z';
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges" aria-hidden="true">'
            . '<rect width="' . $size . '" height="' . $size . '" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
    }
}
