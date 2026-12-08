<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Puzzled 2026, the player's own year-in-review story (docs/features/feature_flags.md "PUZZLED_2026"): always the
 * signed-in player's own year - the URL carries no player. PuzzledFeature decides who gets it: while the flag is off
 * everybody but an admin gets a 404 - a guest too, so no sign-in redirect hints at the page (that is why there is no
 * #[IsGranted] here). Once the flag is on, a guest goes through the sign-in and back (LoginEntryPoint).
 *
 * `?as={code}`: an admin's read-only preview of another player's story (any tier while the feature is dark) - a 404
 * for everybody else, even with the flag on, before the code is even looked up. The page shows the "Admin preview"
 * bar and must offer no share and no public-page toggle (`isAdminPreview`).
 *
 * Personal: never indexed, never shared-cached.
 */
final class PuzzledStoryController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private PlayerRepository $playerRepository,
        readonly private GetPlayerProfile $getPlayerProfile,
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

        if ($this->puzzledFeature->isVisibleTo($viewer) === false) {
            // Only once the story is out does a guest learn it exists: the sign-in, then back here
            if ($this->puzzledFeature->isOn() && $viewer === null) {
                $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
            }

            throw new NotFoundHttpException();
        }

        if ($viewer === null) {
            throw new NotFoundHttpException();
        }

        return $this->story($viewer, false);
    }

    private function adminPreview(string $code): Response
    {
        $code = trim($code);

        if ($code === '') {
            throw new NotFoundHttpException();
        }

        // Case-insensitive like every code lookup; an unknown code is a 404 (PlayerNotFound)
        $player = $this->playerRepository->getByCode($code);

        return $this->story($this->getPlayerProfile->byId($player->id->toString()), true);
    }

    private function story(PlayerProfile $owner, bool $isAdminPreview): Response
    {
        $response = $this->render('puzzled/story.html.twig', [
            'owner' => $owner,
            'isAdminPreview' => $isAdminPreview,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
