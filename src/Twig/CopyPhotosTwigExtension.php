<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\CopyPhotos\CopyPhotoSection;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `own_copy_photos(item_id)` - the photos of the signed-in player's own collection item for
 * templates/copy_photos/_section.html.twig, so whatever sheet includes the section needs no word about them. Null for
 * anybody else's item (CopyPhotoUrls takes no player id).
 */
final class CopyPhotosTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private CopyPhotoUrls $copyPhotoUrls,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('own_copy_photos', fn (string $itemId): null|CopyPhotoSection => $this->copyPhotoUrls->ofCollectionItem($itemId)),
        ];
    }
}
