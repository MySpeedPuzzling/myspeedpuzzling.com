<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The team's actions on an event's Photos page (docs/features/galleries.md §4.2) - Hide / Show again of a shared finish
 * on the Community tab, Delete of an Official photo: a POST of the event's team with the page's token, back to the page it came from (`return`, ReturnUrl). Anybody else - and every
 * request with event photos off - gets "not found"; the handler checks the team and the result's event again.
 */
abstract class AbstractEventResultPhotosVisibilityController extends AbstractController
{
    private EventPhotosFeature $eventPhotosFeature;

    private RetrieveLoggedUserProfile $retrieveLoggedUserProfile;

    #[Required]
    public function setEventResultPhotosVisibilityServices(
        EventPhotosFeature $eventPhotosFeature,
        RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ): void {
        $this->eventPhotosFeature = $eventPhotosFeature;
        $this->retrieveLoggedUserProfile = $retrieveLoggedUserProfile;
    }

    public static function csrfTokenId(string $competitionId): string
    {
        return 'event_photos_manage_' . strtolower($competitionId);
    }

    /**
     * The session token of a player's own Community actions on the event's page (docs/features/galleries.md E3): the
     * upload's attach and the uploader's Delete - any signed-in player, not only the team
     */
    public static function uploadTokenId(string $competitionId): string
    {
        return 'event_photos_upload_' . strtolower($competitionId);
    }

    /**
     * A signed-in player's own action on the event's page (uploadTokenId()) - not found for a guest or with event photos
     * off
     *
     * @return string the acting player's id
     */
    protected function assertSignedIn(string $competitionId, Request $request): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($this->eventPhotosFeature->isEnabled() === false || $profile === null) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::uploadTokenId($competitionId), $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        return $profile->playerId;
    }

    /**
     * Event photos off: not found, before anything is read
     */
    protected function assertEnabled(): void
    {
        if ($this->eventPhotosFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * @return string the acting player's id
     */
    protected function assertTeam(string $competitionId, Request $request): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if (
            $this->eventPhotosFeature->isEnabled() === false
            || $profile === null
            || $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false
        ) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::csrfTokenId($competitionId), $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        return $profile->playerId;
    }

    protected function back(string $competitionId, Request $request, string $view = 'community'): RedirectResponse
    {
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $return !== null
            ? $this->redirect((string) $return, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('event_photos_by_id', ['competitionId' => $competitionId, 'view' => $view], Response::HTTP_SEE_OTHER);
    }
}
