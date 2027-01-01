<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

readonly final class GetBrandLogos
{
    public function __construct(
        private Connection $database,
        private ImageThumbnailTwigExtension $imageThumbnail,
        private CacheInterface $brandLogosCache,
    ) {
    }

    /**
     * The logos of the approved brands that have one (few do), by the brand's name: a list whose rows know a brand only by its
     * name asks here for the filter's rows. A new logo shows within the hour, the replaced file stays until then
     * (ChangeManufacturerLogoHandler).
     *
     * @return array<string, string> name => address of the small picture
     */
    public function byName(): array
    {
        return $this->brandLogosCache->get('brand_logos_v1', function (ItemInterface $item): array {
            $item->expiresAfter(3600);

            // One name can stand for several brands (docs/features/brand-duplicates.md): the oldest one's logo
            /** @var array<string, string> $logos */
            $logos = $this->database
                ->executeQuery('SELECT DISTINCT ON (name) name, logo FROM manufacturer WHERE approved AND logo IS NOT NULL ORDER BY name, id')
                ->fetchAllKeyValue();

            return array_map(fn (string $logo): string => $this->imageThumbnail->thumbnailUrl($logo, 'puzzle_small'), $logos);
        });
    }
}
