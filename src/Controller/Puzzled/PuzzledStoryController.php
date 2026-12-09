<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Puzzled;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledStoryAvailability;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledMosaic;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\Puzzled\StoryPlan;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Puzzled 2026, the player's own year-in-review story (docs/features/feature_flags.md "PUZZLED_2026"): always the
 * signed-in player's own year - the URL carries no player. PuzzledFeature decides who gets it: while the flag is off
 * everybody but an admin gets a 404 - a guest too, so no sign-in redirect hints at the page (that is why there is no
 * #[IsGranted] here). Once the flag is on, a guest goes through the sign-in and back (LoginEntryPoint).
 *
 * A year without a solve has no story (PuzzledStoryAvailability, Jan 2026-12-09): after the gate, the player is sent to
 * the Hub - so is an admin's preview of such a player, which shows what the player gets.
 *
 * `?as={code}`: an admin's read-only preview of another player's story (any tier while the feature is dark) - a 404
 * for everybody else, even with the flag on, before the code is even looked up. The page shows the "Admin preview"
 * bar and must offer no share and no public-page toggle (`isAdminPreview`).
 *
 * The recap is made fresh before the page renders (EnsureYearRecap - an admin's preview may compute it too; it never
 * shares or toggles anything), then read as the viewer sees it (GetYearRecap) and told by the slides StoryPlan picks.
 * A standalone page (templates/puzzled/story.html.twig, Encore entry `puzzled_story`), no site chrome.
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
        readonly private EnsureYearRecap $ensureYearRecap,
        readonly private PuzzledStoryAvailability $puzzledStoryAvailability,
        readonly private GetYearRecap $getYearRecap,
        readonly private NameTagQrCode $qrCode,
        readonly private PuzzledMosaic $puzzledMosaic,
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

        // Only after the gate (a 404 above tells nothing): a year without a solve has no story - the Hub instead
        if ($this->puzzledStoryAvailability->hasYear($viewer) === false) {
            return $this->redirectToRoute('hub');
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
        $owner = $this->getPlayerProfile->byId($player->id->toString());

        if ($this->puzzledStoryAvailability->hasYear($owner) === false) {
            return $this->redirectToRoute('hub');
        }

        return $this->story($owner, true);
    }

    private function story(PlayerProfile $owner, bool $isAdminPreview): Response
    {
        $this->ensureYearRecap->ensure($owner->playerId, self::YEAR);
        $recap = $this->getYearRecap->forOwner($owner->playerId, self::YEAR);

        // "Continue on your phone" (desktop, the share slide): the own story's address - never the admin's preview
        $phoneQr = null;
        if ($isAdminPreview === false) {
            $phoneQr = $this->qrCode->svg($this->generateUrl('puzzled_story', [], UrlGeneratorInterface::ABSOLUTE_URL));
        }

        $response = $this->render('puzzled/story.html.twig', [
            'owner' => $owner,
            'isAdminPreview' => $isAdminPreview,
            'recap' => $recap,
            'plan' => StoryPlan::of($recap),
            'year' => self::YEAR,
            'phoneQr' => $phoneQr,
            // The colour slide's picture (PuzzledMosaic) - the owner's own story and an admin's preview alike
            'mosaicUrl' => $recap?->colours !== null && $recap->colours->tiles !== []
                ? $this->generateUrl('puzzled_mosaic', ['playerId' => $owner->playerId, 'version' => $this->puzzledMosaic->versionOf($owner->playerId, $recap->colours)])
                : null,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
