<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Query\GetGalleryEligibleResults;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Services\Gallery\GalleryMembershipCap;
use SpeedPuzzling\Web\Value\GalleryResultIds;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add to gallery" (docs/features/galleries.md §6.4): the modal listing the player's albums - a check where the picked
 * finishes are already - and "New gallery" (the lock at the cap). Opened from the photo viewer and the result (one
 * finish) and from `photos_select` (`results[]`, many). Only the player's own finishes with a photo count; somebody
 * else's id is simply not one of them.
 */
final class AddToGalleryPickerController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGalleryEligibleResults $getGalleryEligibleResults,
        readonly private GetPlayerGalleries $getPlayerGalleries,
        readonly private GalleryMembershipCap $galleryMembershipCap,
    ) {
    }

    #[Route(
        path: '/{_locale}/add-to-gallery',
        name: 'gallery_add_to',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $resultIds = $this->getGalleryEligibleResults->among($owner->playerId, GalleryResultIds::from($request->query->all()['results'] ?? null));
        $galleries = $this->getPlayerGalleries->ownedBy($owner->playerId, $owner->isPrivateProfile, $resultIds);
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        return GalleryOwnerRequest::ownersOnly($this->render($isModal ? 'gallery/_add_to_gallery_modal.html.twig' : 'gallery/add_to_gallery_page.html.twig', [
            'result_ids' => $resultIds,
            'galleries' => $galleries,
            'lock' => $this->galleryMembershipCap->lockOf($owner->playerId, count($galleries), $owner->activeMembership),
            'albums' => count($galleries),
        ]));
    }
}
