<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPhotos;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * "Hide from my profile" / "Show on my profile" on a tile of the player's own photo row or grid
 * (docs/features/result-photos.md "Hide from my profile"): a POST of the signed-in player with the session token, back to
 * the page it came from (`return`, ReturnUrl), else their profile. A guest gets "not found"; the handler checks the rule.
 */
abstract class AbstractProfileHiddenResultPhotosController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'profile-hidden-result-photos';

    private RetrieveLoggedUserProfile $retrieveLoggedUserProfile;

    #[Required]
    public function setProfileHiddenResultPhotosServices(RetrieveLoggedUserProfile $retrieveLoggedUserProfile): void
    {
        $this->retrieveLoggedUserProfile = $retrieveLoggedUserProfile;
    }

    /**
     * @return string the acting player's id
     */
    protected function assertSignedIn(Request $request): string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        return $profile->playerId;
    }

    protected function back(string $playerId, Request $request): RedirectResponse
    {
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $return !== null
            ? $this->redirect((string) $return, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('player_profile', ['playerId' => $playerId], Response::HTTP_SEE_OTHER);
    }
}
