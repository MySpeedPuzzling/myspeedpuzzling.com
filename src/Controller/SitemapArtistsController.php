<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtistPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The artists list and every indexable artist page (ArtistPageStats::isIndexableArtist() - the rule of the page's
 * robots meta), page 1 only: crawlers reach pages 2+ through the pagination links. `lastmod` is the day the artist
 * itself last changed - never the puzzle sitemap's floor.
 */
final class SitemapArtistsController extends AbstractController
{
    use SitemapResponseTrait;

    public function __construct(
        readonly private GetArtistPages $getArtistPages,
    ) {
    }

    #[Route(path: '/sitemap-artists.xml', name: 'sitemap_artists')]
    public function __invoke(): Response
    {
        // The A-Z list only once it lists an artist - empty, it is noindex (artist/directory.html.twig)
        $entries = $this->getArtistPages->anyListed() ? $this->localizedEntries('artists') : [];

        foreach ($this->getArtistPages->indexableForSitemap() as $artist) {
            array_push($entries, ...$this->localizedEntries('artist_detail', [
                'slug' => $artist['slug'],
            ], $artist['updatedAt']->format('Y-m-d')));
        }

        return $this->urlsetResponse($entries);
    }
}
