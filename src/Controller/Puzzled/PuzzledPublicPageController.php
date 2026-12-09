<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPuzzledPublicPage;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryPage;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\Puzzled\PuzzledStoryMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The opt-in public page of a player's Puzzled 2026 (docs/features/puzzled-2026.md "The public page", Jan 2026-12-09):
 * the owner's whole story, read-only, for anyone with the link - only once the owner turned it on on their share step
 * (PuzzledPublicPageSwitchController; a private owner after a warning). The owner's own facts as they see them (their
 * name too); everybody else in it follows THIS viewer's rules (GetYearRecap: a private co-puzzler stays masked for a
 * guest, the viewer's blocks hide) and the owner's blocks on top.
 *
 * One 404 for every refusal, and the first one before the code is even looked up: the pages are dark for everybody but
 * an admin (PuzzledFeature::isPublicPageVisible()); then an unknown code, a page not turned on (an admin too - any other
 * year only through the `?as=` preview), a private owner who did not confirm, a block between the owner and the viewer
 * either way, and a year without a solve all look the same.
 *
 * `private, no-store` and `noindex` (PuzzledStoryPage): turning the page off takes effect with the next request. In the
 * apps it opens as the story does (NativePathConfiguration::FULL_SCREEN_STORY_ROUTES).
 */
final class PuzzledPublicPageController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetPuzzledPublicPage $getPuzzledPublicPage,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private PuzzledStoryAvailability $puzzledStoryAvailability,
        readonly private PuzzledStoryPage $puzzledStoryPage,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026/{code}',
        name: 'puzzled_public',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'code' => '[^/]{1,64}',
        ],
        methods: ['GET'],
    )]
    public function __invoke(string $code): Response
    {
        // Before the code is read: while dark nobody but an admin learns whether it exists
        if ($this->puzzledFeature->isPublicPageVisible() === false) {
            throw new NotFoundHttpException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $page = $this->getPuzzledPublicPage->byCode($code, PuzzledStoryController::YEAR, $viewer?->playerId);

        if ($page === null || $this->puzzledFeature->isPublicPageOpenTo($page) === false) {
            throw new NotFoundHttpException();
        }

        try {
            $owner = $this->getPlayerProfile->byId($page->ownerId);
        } catch (PlayerNotFound) {
            throw new NotFoundHttpException();
        }

        if ($this->puzzledStoryAvailability->hasYear($owner) === false) {
            throw new NotFoundHttpException();
        }

        // "See your own Puzzled 2026": a guest goes through the sign-in and back to their own story (the story's own
        // entry point), a player with a story straight there; a player without a solve this year has none to see
        $ownStoryUrl = $viewer === null || $this->puzzledStoryAvailability->isStoryFor($viewer)
            ? $this->generateUrl('puzzled_story')
            : null;

        return $this->puzzledStoryPage->render($owner, PuzzledStoryMode::PublicPage, $ownStoryUrl);
    }
}
