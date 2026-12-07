<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "My galleries" (docs/features/galleries.md §6.3) - from the user menu and the apps' You page. G1: the photo wall's
 * card only ("My photos · Shared by link / Not shared / Paused" → "Share my photos"); the player's albums and "Shared
 * with you" come with G2 / G3.
 */
final class MyGalleriesController extends AbstractController
{
    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGallery $getGallery,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-galerie',
            'en' => '/en/my-galleries',
            'es' => '/es/mis-galerias',
            'ja' => '/ja/マイギャラリー',
            'fr' => '/fr/mes-galeries',
            'de' => '/de/meine-galerien',
        ],
        name: 'my_galleries',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $response = $this->render('gallery/my_galleries.html.twig', [
            'wall' => $this->getGallery->photoWallOf($owner->playerId),
        ]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
