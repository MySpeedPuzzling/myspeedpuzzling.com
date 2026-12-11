<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Services\ResultImageVersion;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCard;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryUrls;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ResultShareFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The share sheet of a result (docs/features/home-feed/phase-3-reactions-share.md "The share sheet", Jan 2026-12-11):
 * a preview of the chosen card, the format (Square · Story), Share, Copy image, Save image, Copy link. For the result's
 * own people only (its tracker, every registered pair/team member - SolvedPuzzleDetail::isOwnedBy()), 404 for everybody
 * else:
 *
 * - **Square** - the 800×800 result card of whoever may edit it (`/result-image/{id}?e=`, ResultCardPhoto: the cover
 *   whether the result shows its photos to others or not), for every owner;
 * - **Story** - the 9:16 story card (signed), only while the tracker may share it (ReactableResult::canBeSharedBy():
 *   the tracker's own public, finished, non-secret result).
 *
 * The format the player picked last comes back (cookie ResultShareFormat::COOKIE, set by result_share_controller.js) -
 * read here, so the sheet opens on it without a swap. Web: the site modal, or a page; the apps: a native modal
 * (NativePathConfiguration::SHARE_SHEET_ROUTES).
 */
final class ResultShareSheetController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private ResultStoryCard $resultStoryCard,
        readonly private ResultStoryUrls $resultStoryUrls,
        readonly private ResultCardPhoto $resultCardPhoto,
        readonly private ResultImageVersion $resultImageVersion,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/share',
        name: 'result_social_share',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw $this->createNotFoundException();
        }

        try {
            $result = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
            $tracker = $this->getPlayerProfile->byId($result->playerId);
        } catch (PuzzleSolvingTimeNotFound | PlayerNotFound) {
            throw $this->createNotFoundException();
        }

        if ($result->isOwnedBy($viewer->playerId) === false) {
            throw $this->createNotFoundException();
        }

        // The square card: the owners' own variant (`?e=`), under the version of what it shows (an edited time gets a new card at once)
        $squareUrl = $this->generateUrl('result_image', [
            'timeId' => strtolower($result->timeId),
            'v' => $this->resultImageVersion->of($result, $tracker, $this->resultCardPhoto->pathFor($result, true)),
            'e' => $this->resultCardPhoto->editorKey($result->timeId),
        ]);

        // The story card: the tracker's own public result only - the story card's own gate, asked live
        $storyUrl = null;
        $facts = null;
        $reactable = $this->getReactableResult->forViewer([$result->timeId], $viewer->playerId)[strtolower($result->timeId)] ?? null;

        if ($reactable !== null && $reactable->canBeSharedBy($viewer->playerId)) {
            $facts = $this->resultStoryCard->facts($result->timeId, $request->getLocale());
            $storyUrl = $facts !== null ? $this->resultStoryUrls->cardUrl($result->timeId) : null;
        }

        // all(), not getString(): a cookie sent as an array would make getString() answer 400
        $remembered = $request->cookies->all()[ResultShareFormat::COOKIE] ?? null;
        $format = ResultShareFormat::remembered(is_string($remembered) ? $remembered : '', storyOffered: $storyUrl !== null);

        $response = $this->render($request->headers->get('Turbo-Frame') === 'modal-frame' ? 'result_social/share_modal.html.twig' : 'result_social/share.html.twig', [
            'result' => $result,
            'square_url' => $squareUrl,
            'story_url' => $storyUrl,
            'facts' => $facts,
            'format' => $format,
            'back_url' => $request->query->getBoolean('from_detail') ? $this->generateUrl('puzzle_result_detail', ['timeId' => $result->timeId]) : null,
        ]);
        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
