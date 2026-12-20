<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryPage;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\Puzzled\PuzzledStoryMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Puzzled 2026, the player's own year-in-review story (docs/features/puzzled-2026.md, live for everybody since
 * 2026-12-11): always the signed-in player's own year - the URL carries no player. PuzzledFeature decides who gets it:
 * a guest gets the community's year, ending in "sign in to see your own" (isCommunityStoryFor(), Jan 2026-12-19 - the
 * App Store's in-app event leads here through the Home).
 *
 * A year without a solve yet is the community tier (the community's year and an invitation to add a puzzle) - so is an
 * admin's preview of such a player, which shows what the player gets.
 *
 * `?as={code}`: an admin's read-only preview of another player's story - a 404 for everybody else, before the code is
 * even looked up. The page shows the "Admin preview"
 * bar and must offer no share and no public-page toggle (`isAdminPreview`).
 *
 * PuzzledStoryPage tells it (shared with the opt-in public page, PuzzledPublicPageController): the recap made fresh
 * (an admin's preview may compute it too; it never shares or toggles anything), read as the viewer sees it
 * (GetYearRecap), the slides StoryPlan picks. A standalone page (templates/puzzled/story.html.twig, Encore entry
 * `puzzled_story`), no site chrome.
 *
 * Personal: never indexed, never shared-cached.
 */
final class PuzzledStoryController extends AbstractController
{
    public const int YEAR = 2026;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private PlayerRepository $playerRepository,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private PuzzledStoryPage $puzzledStoryPage,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzled/2026',
        name: 'puzzled_story',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($request->query->has('as')) {
            // Before the code is even read: a non-admin learns nothing, not even whether the code exists
            if ($this->puzzledFeature->isAdmin() === false) {
                throw new NotFoundHttpException();
            }

            return $this->adminPreview($request->query->getString('as'));
        }

        if ($this->puzzledFeature->isCommunityStoryFor($viewer)) {
            return $this->puzzledStoryPage->renderCommunity();
        }

        if ($viewer === null || $this->puzzledFeature->isVisibleTo($viewer) === false) {
            throw new NotFoundHttpException();
        }

        return $this->puzzledStoryPage->render($viewer, PuzzledStoryMode::Own);
    }

    private function adminPreview(string $code): Response
    {
        $code = trim($code);

        if ($code === '') {
            throw new NotFoundHttpException();
        }

        // Case-insensitive like every code lookup; an unknown code is a 404 (PlayerNotFound)
        $player = $this->playerRepository->getByCode($code);
        $owner = $this->getPlayerProfile->byId($player->id->toString());

        return $this->puzzledStoryPage->render($owner, PuzzledStoryMode::AdminPreview);
    }
}
