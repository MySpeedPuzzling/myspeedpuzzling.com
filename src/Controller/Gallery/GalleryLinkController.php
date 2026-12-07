<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\PreferredLocale;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A gallery's link `/g/{token}` - what is shared (docs/features/galleries.md §5.4). Without a language, so the language of
 * the person who shares it never becomes the visitor's: a 302 to the gallery page in the language of the signed-in
 * player's profile, else the browser's, else English (PreferredLocale, the CompeteLinkController pattern). A gallery the
 * visitor may not see - unknown, reset, stopped, blocked, a private owner's unconfirmed link - is the one 404 page.
 */
final class GalleryLinkController extends AbstractController
{
    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private PreferredLocale $preferredLocale,
    ) {
    }

    #[Route(path: '/g/{token}', name: 'gallery_link', requirements: ['token' => '[1-9A-HJ-NP-Za-km-z]{22}'], methods: ['GET'])]
    public function __invoke(Request $request, string $token): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $gallery = $this->getGallery->byToken($token);

        if ($gallery === null || $this->galleryAccess->canView($gallery, GalleryResolvedBy::Token) === false) {
            return GalleryLinkHeaders::apply($this->render('gallery/link_gone.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        return GalleryLinkHeaders::apply($this->redirectToRoute('gallery', [
            'token' => $gallery->shareToken,
            '_locale' => $this->preferredLocale->of($request),
        ]));
    }
}
