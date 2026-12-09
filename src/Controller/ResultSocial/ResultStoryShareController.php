<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCard;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The web's share page of a result's story card (docs/features/home-feed/phase-3-reactions-share.md "The share page"):
 * the preview (the very signed JPEG), Share where the browser shares files, else Save image + Copy link. The tracker
 * of a public result only - 404 for everybody else. In the site modal, or a page.
 */
final class ResultStoryShareController extends AbstractController
{
    public function __construct(
        readonly private ReactionsFeature $reactionsFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private ResultStoryCard $resultStoryCard,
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

        if ($viewer === null || $this->reactionsFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        // The tracker's own setting decides (forCard(): nobody revealed, nobody hidden) - and only the tracker shares
        $result = $this->getReactableResult->forCard($timeId);

        if ($result === null || $result->canBeSharedBy($viewer->playerId) === false) {
            throw $this->createNotFoundException();
        }

        $facts = $this->resultStoryCard->facts($result->timeId, $request->getLocale());

        if ($facts === null) {
            throw $this->createNotFoundException();
        }

        $response = $this->render($request->headers->get('Turbo-Frame') === 'modal-frame' ? 'result_social/share_modal.html.twig' : 'result_social/share.html.twig', [
            'result' => $result,
            'facts' => $facts,
            'back_url' => $request->query->getBoolean('from_detail') ? $this->generateUrl('puzzle_result_detail', ['timeId' => $result->timeId]) : null,
        ]);
        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
