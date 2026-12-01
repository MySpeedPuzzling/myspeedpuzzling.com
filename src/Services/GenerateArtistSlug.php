<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\ArtistSlugRedirectRepository;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * A unique, lower-case ascii slug for an artist's name - like GenerateManufacturerSlug: a taken one gets -2, -3, …;
 * the slug of a renamed or merged artist stays taken (ArtistSlugRedirect), it redirects. Slugs created in the same
 * flush are not in the database yet - the caller passes them ($alsoTaken).
 */
readonly final class GenerateArtistSlug
{
    public function __construct(
        private SluggerInterface $slugger,
        private ArtistRepository $artistRepository,
        private ArtistSlugRedirectRepository $artistSlugRedirectRepository,
    ) {
    }

    /**
     * @param list<string> $alsoTaken Slugs handed out in this flush already
     * @param null|Artist $for A renamed artist - its own slug and its own old slugs are free for it
     */
    public function fromName(string $name, array $alsoTaken = [], null|Artist $for = null): string
    {
        $base = strtolower((string) $this->slugger->slug($name));

        if ($base === '') {
            // microtime() as entropy, not as a time - a name of nothing but signs the slugger drops
            $base = 'artist-' . substr(md5($name . microtime()), 0, 8);
        }

        $slug = $base;
        $suffix = 2;

        while ($this->isTaken($slug, $alsoTaken, $for)) {
            $slug = $base . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * @param list<string> $alsoTaken
     */
    private function isTaken(string $slug, array $alsoTaken, null|Artist $for): bool
    {
        if (in_array($slug, $alsoTaken, true)) {
            return true;
        }

        if ($for !== null && $for->slug === $slug) {
            return false;
        }

        if ($this->artistRepository->slugExists($slug)) {
            return true;
        }

        $redirect = $this->artistSlugRedirectRepository->find($slug);

        return $redirect !== null && ($for === null || $redirect->pointsAt($for) === false);
    }
}
