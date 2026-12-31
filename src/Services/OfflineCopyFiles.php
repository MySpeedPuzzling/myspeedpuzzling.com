<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\Asset\Packages;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookupInterface;

/**
 * The files a page's offline copy needs (public/service-worker.js): the scripts of its own entry, the site's stylesheet and the
 * fonts. The service worker stores them all before the copy itself, so a stored copy never points at a file the device lacks.
 */
readonly final class OfflineCopyFiles
{
    private const array FONTS = ['fonts/rubik/rubik-latin.woff2', 'fonts/rubik/rubik-latin-ext.woff2', 'build/fonts/bootstrap-icons.woff2?'];

    public function __construct(
        private EntrypointLookupInterface $entrypointLookup,
        private Packages $packages,
    ) {
    }

    /**
     * @param list<string> $styles more style entries the copy links
     *
     * @return list<string>
     */
    public function ofEntry(string $entry, array $styles = []): array
    {
        $files = $this->entrypointLookup->getJavaScriptFiles($entry);

        foreach (['app', ...$styles] as $style) {
            $files = [...$files, ...$this->entrypointLookup->getCssFiles($style)];
        }

        // Each file is handed out once per request: the layout's own tags need them too
        $this->entrypointLookup->reset();

        $files = array_values(array_filter($files, is_string(...)));

        foreach (self::FONTS as $font) {
            $files[] = $this->packages->getUrl($font);
        }

        return array_values(array_unique($files));
    }
}
