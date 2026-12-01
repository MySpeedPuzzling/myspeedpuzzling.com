<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Query\GetArtistClaims;
use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The admins' queue of artist page claims and requests (docs/features/artists/README.md "P6"): approve or reject each
 * with optional words for the player's e-mail; below it the last decisions and every page's maintainers with
 * "Remove". Admins only - `^/admin` (moderators edit artist pages, they do not hand them out).
 */
final class ArtistClaimsController extends AbstractController
{
    public function __construct(
        private readonly GetArtistClaims $getArtistClaims,
        private readonly GetArtistMaintainers $getArtistMaintainers,
    ) {
    }

    #[Route(path: '/admin/artist-claims', name: 'admin_artist_claims', methods: ['GET'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(): Response
    {
        return $this->render('admin/artist_claims.html.twig', [
            'pending' => $this->getArtistClaims->pending(),
            'decided' => $this->getArtistClaims->recentlyDecided(),
            'maintainers' => $this->getArtistMaintainers->allForAdmin(),
        ]);
    }
}
