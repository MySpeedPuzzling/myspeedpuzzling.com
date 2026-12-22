<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;

/**
 * The absolute URL the public API gives next to every storage path it returns (`avatar` + `avatar_url`, `image` +
 * `image_url`, …; docs/features/api/README.md "Image URLs").
 *
 * Always hand it the very value that goes into the path field - already masked for a private player, an embargoed
 * picture or a secret round puzzle - never the entity's or an unmasked column: no path, no URL.
 */
readonly final class ApiImageUrl
{
    public const string URL_DESCRIPTION = 'Absolute URL of the picture, ready to use. Null exactly when there is no picture to show: '
        . 'none was uploaded, or it is hidden from this token (a private player, a picture kept secret until its reveal). '
        . 'Treat it as opaque: do not parse it and do not build your own - its host, format and size may change.';

    public const string PATH_DESCRIPTION = 'Deprecated: a raw storage path, not a URL. Use the field of the same name with the _url suffix instead.';

    public const string PATH_DEPRECATION = 'A raw storage path - use the _url field next to it.';

    /** Avatars and logos: fits 200×200 px */
    private const string PRESET = 'puzzle_small';

    /** Puzzle pictures: fits 400×400 px - 200 is too little for a box on a high-density screen */
    private const string PUZZLE_PRESET = 'puzzle_medium';

    public function __construct(
        private ImageThumbnailTwigExtension $imageThumbnail,
    ) {
    }

    /**
     * An avatar or a logo
     */
    public function of(null|string $path): null|string
    {
        return $this->url($path, self::PRESET);
    }

    public function ofPuzzle(null|string $path): null|string
    {
        return $this->url($path, self::PUZZLE_PRESET);
    }

    private function url(null|string $path, string $preset): null|string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        // Old file names carry spaces and accents; a browser encodes them in an <img src>, an API client does not
        $encodedPath = implode('/', array_map(rawurlencode(...), explode('/', $path)));

        return $this->imageThumbnail->thumbnailUrl($encodedPath, $preset);
    }
}
