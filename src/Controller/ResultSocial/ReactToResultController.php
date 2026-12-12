<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Message\SetResultReaction;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReactionKind;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Applause on a result (docs/features/home-feed/phase-3-reactions-share.md "The react answer"). The POST carries the
 * wanted state (`on=1|0`), never "toggle", and `kind=applause` - any other kind (the removed "want") is a 404. Answers a
 * Turbo Stream that morphs every applause control of this result on the page (the feed card and an open result detail
 * at once), a toast only for a failure - without the stream header a 303 back. A result the player may not react to is
 * a 404, as one they cannot see.
 */
final class ReactToResultController extends AbstractController
{
    public function __construct(
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private GetResultReactions $getResultReactions,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $resultSocialReactLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/react',
        name: 'result_social_react',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        // The viewer not opted out of applause (docs/features/home-feed/phase-4-comments.md)
        if ($viewer === null || $this->reactionsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $kind = ReactionKind::tryFrom($request->request->getString('kind'));
        $result = $this->getReactableResult->forViewer([$timeId], $viewer->playerId)[strtolower($timeId)] ?? null;

        if ($kind === null || $result === null || $result->canBeReactedToBy($viewer->playerId) === false) {
            throw $this->createNotFoundException();
        }

        $on = $request->request->getString('on') === '1';

        $toast = null;
        $toastType = 'success';

        if ($this->isCsrfTokenValid('result_social', $request->request->getString('_token')) === false) {
            $toast = 'reactions.failed';
            $toastType = 'danger';
        } elseif ($this->resultSocialReactLimiter->create($viewer->playerId)->consume()->isAccepted() === false) {
            $toast = 'reactions.too_many';
            $toastType = 'warning';
        } else {
            $this->messageBus->dispatch(new SetResultReaction(
                playerId: $viewer->playerId,
                solvingTimeId: $result->timeId,
                kind: $kind,
                on: $on,
            ));
        }

        // "Applauded by" only when the page shows the line (the result detail sends `by=1`): the feed and the lists pay
        // nothing - the same statement either way
        $counts = $this->getResultReactions->countsFor([$result->timeId], $viewer->playerId, withNames: $request->request->getString('by') === '1')[strtolower($result->timeId)] ?? null;

        if (str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html') === false) {
            $back = ReturnUrl::tryFrom($request->request->getString('return'));

            return $this->redirect($back !== null ? (string) $back : $this->generateUrl('puzzle_result_detail', ['timeId' => $result->timeId]), Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('result_social/_react.stream.html.twig', [
            'result' => $result,
            'counts' => $counts,
            'toast' => $toast,
            'toast_type' => $toastType,
            // The hands' accessible name as the page showed it ("Applaud Anna's finish") - echoed back, escaped by Twig
            'label' => mb_substr(trim($request->request->getString('label')), 0, 200),
        ]);
        $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        if ($toast === 'reactions.too_many') {
            $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $response;
    }
}
