<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Who applauded" (docs/features/home-feed/phase-3-reactions-share.md): signed in only, 50 a page, newest first;
 * players the viewer blocks left out, private players only as the closing line "and 3 private puzzlers" - no name,
 * code, avatar, link or id. One route, three bodies: the inline Turbo Frame under the result detail's row, the site
 * modal (`modal-frame`), and a page - the apps' native sheet (NativePathConfiguration::REACTIONS_SHEET_ROUTES).
 */
final class ResultReactionsController extends AbstractController
{
    public const string FRAME_PREFIX = 'rx-who-';

    public function __construct(
        readonly private ReactionsFeature $reactionsFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private GetResultReactions $getResultReactions,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/applause',
        name: 'result_social_reactions',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->reactionsFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $result = $this->getReactableResult->forViewer([$timeId], $viewer->playerId)[strtolower($timeId)] ?? null;

        if ($result === null || $result->reactable === false) {
            throw $this->createNotFoundException();
        }

        $page = $this->getResultReactions->applauders($result->timeId, max(0, $request->query->getInt('offset')), $viewer->playerId);
        $frame = (string) $request->headers->get('Turbo-Frame');

        $template = match (true) {
            str_starts_with($frame, self::FRAME_PREFIX), str_starts_with($frame, 'rx-more-') => 'result_social/_reactors_frame.html.twig',
            $frame === 'modal-frame' => 'result_social/reactions_modal.html.twig',
            default => 'result_social/reactions.html.twig',
        };

        $response = $this->render($template, [
            'result' => $result,
            'page' => $page,
            'offset' => max(0, $request->query->getInt('offset')),
            'frame_id' => self::FRAME_PREFIX . strtolower($result->timeId),
        ]);
        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
