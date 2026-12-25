<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "Who applauded" (docs/features/home-feed/phase-3-reactions-share.md "Who applauded"): signed in only, 50 a page -
 * "You" first, then the people the viewer follows, then newest; players the viewer blocks left out, private players
 * only as the closing line "and 3 private puzzlers" - no name, code, avatar, link or id. One route, four bodies: the
 * inline Turbo Frame under the result detail's attempt, the site modal (`modal-frame`, a sheet on phones), the desktop
 * popover (`?popover=1` + `Turbo-Frame: rx-popover`, 8 rows + "Show all") and a page - the apps' native sheet
 * (NativePathConfiguration::REACTIONS_SHEET_ROUTES). One statement: the rows with the header's count.
 */
final class ResultReactionsController extends AbstractController
{
    public const string FRAME_PREFIX = 'rx-who-';

    // The desktop popover's rows before "Show all" (reactions_who_controller.js)
    public const int POPOVER_ROWS = 8;

    public function __construct(
        readonly private ReactionsVisibility $reactionsVisibility,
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

        // An opted-out viewer sees no applause anywhere (docs/features/home-feed/phase-4-comments.md); an owner's opt-out
        // does not hide it from others
        // Anyone may see who applauded, guests too (Jan 2026-12-11: "anyone should be able to see"): a guest reveals no
        // private player (PrivateProfileAccess) and hides nobody - the list then names exactly the public applauders
        if ($this->reactionsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $viewerId = $viewer?->playerId;
        $result = $this->getReactableResult->forViewer([$timeId], $viewerId)[strtolower($timeId)] ?? null;

        if ($result === null || $result->reactable === false) {
            throw $this->createNotFoundException();
        }

        $frame = (string) $request->headers->get('Turbo-Frame');
        $popover = $request->query->getBoolean('popover') && $frame === 'rx-popover';
        $page = $this->getResultReactions->applauders(
            $result->timeId,
            $popover ? 0 : max(0, $request->query->getInt('offset')),
            $viewerId,
            $popover ? self::POPOVER_ROWS : GetResultReactions::PAGE,
        );

        $template = match (true) {
            $popover => 'result_social/_reactors_popover.html.twig',
            str_starts_with($frame, self::FRAME_PREFIX), str_starts_with($frame, 'rx-more-') => 'result_social/_reactors_frame.html.twig',
            $frame === 'modal-frame' => 'result_social/reactions_modal.html.twig',
            default => 'result_social/reactions.html.twig',
        };

        $response = $this->render($template, [
            'result' => $result,
            'page' => $page,
            'offset' => max(0, $request->query->getInt('offset')),
            'frame_id' => self::FRAME_PREFIX . strtolower($result->timeId),
            // The header's number = the post's count (the unfiltered total, like every count)
            'total' => $page->total,
        ]);
        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
