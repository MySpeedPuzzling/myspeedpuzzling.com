<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Results\ArtistOption;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public artist filters' options (/puzzle - tomselect_sync_controller.js with a search URL;
 * docs/features/artists/README.md "Filters"): `?q=` matched against the folded names, at most GetArtists::FILTER_LIMIT,
 * only artists with a puzzle that is not kept secret (GetArtists::forFilter()) - what the public artist list shows, so
 * open to guests. The same answer for every visitor: cacheable for a few minutes.
 */
final class ArtistFilterOptionsController extends AbstractController
{
    public function __construct(
        private readonly GetArtists $getArtists,
    ) {
    }

    #[Route(path: '/-/artists/filter-options', name: 'artist_filter_options', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, 120);

        $response = new JsonResponse([
            'artists' => array_map(
                static fn (ArtistOption $artist): array => [
                    'value' => $artist->id,
                    'text' => "{$artist->name} ({$artist->puzzlesCount})",
                    'name' => $artist->name,
                    'count' => $artist->puzzlesCount,
                ],
                $this->getArtists->forFilter($query),
            ),
        ]);
        $response->setPublic();
        $response->setMaxAge(300);
        // Same data for every visitor: stop the session listener from downgrading the response to private/no-cache
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
