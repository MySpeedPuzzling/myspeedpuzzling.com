<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Results\ArtistOption;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The artist picker's options (artist_picker_controller.js, docs/features/artists/README.md "Picker"): `?q=` matched
 * against the folded names, at most GetArtists::AUTOCOMPLETE_LIMIT, most puzzles first (secret puzzles never counted),
 * then by name; an empty query answers the most common artists. Signed-in players only - every form with the picker
 * is behind a sign-in (moderators now; "Suggest a change" and the add form later).
 */
final class ArtistAutocompleteController extends AbstractController
{
    public function __construct(
        private readonly GetArtists $getArtists,
    ) {
    }

    #[Route(path: '/-/artists/autocomplete', name: 'artist_autocomplete', methods: ['GET'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): JsonResponse
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, 120);

        $response = new JsonResponse([
            'artists' => array_map(
                static fn (ArtistOption $artist): array => $artist->toJson(),
                $this->getArtists->autocomplete($query),
            ),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
