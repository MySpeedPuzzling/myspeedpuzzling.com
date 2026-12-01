<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One artist for moderators: rename, merge into another artist, delete when no puzzle has it
 * (docs/features/artists/README.md "Moderator tools"). The forms post to their own single-action controllers.
 */
final class ArtistDetailController extends AbstractController
{
    public function __construct(
        private readonly GetArtists $getArtists,
    ) {
    }

    #[Route(path: '/admin/artists/{artistId}', name: 'admin_artist_detail', methods: ['GET'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(string $artistId): Response
    {
        $artist = $this->getArtists->byId($artistId) ?? throw new ArtistNotFound();

        return $this->render('admin/artist_detail.html.twig', [
            'artist' => $artist,
            'puzzles' => $this->getArtists->puzzlesForModerators($artist->id),
        ]);
    }
}
