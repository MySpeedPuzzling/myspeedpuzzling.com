<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The moderators' artist list (docs/features/artists/README.md "Moderator tools"): every artist with its puzzles,
 * most first, a name search - the way to an artist's rename, merge and delete.
 */
final class ArtistsController extends AbstractController
{
    public function __construct(
        private readonly GetArtists $getArtists,
    ) {
    }

    #[Route(path: '/admin/artists', name: 'admin_artists', methods: ['GET'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $query = trim($request->query->getString('q'));

        return $this->render('admin/artists.html.twig', [
            'query' => $query,
            'artists' => $this->getArtists->forModerators($query),
        ]);
    }
}
