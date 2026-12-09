<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultSocial;

use SpeedPuzzling\Web\Message\SetResultReaction;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsFeature;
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
 * 👏 / ♡ on a result (docs/features/home-feed/phase-3-reactions-share.md "The react answer"). The POST carries the
 * wanted state (`on=1|0`), never "toggle". Answers a Turbo Stream that morphs every reactions row of this result on the
 * page (the feed card and an open result detail at once) plus a toast for ♡ (with Undo when it removed) - without the
 * stream header a 303 back. A result the player may not react to is a 404, as one they cannot see.
 */
final class ReactToResultController extends AbstractController
{
    public function __construct(
        readonly private ReactionsFeature $reactionsFeature,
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

        if ($viewer === null || $this->reactionsFeature->isVisible() === false) {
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
        $undo = null;

        if ($this->isCsrfTokenValid('result_social', $request->request->getString('_token')) === false) {
            $toast = 'reactions.failed';
            $toastType = 'danger';
        } elseif ($this->resultSocialReactLimiter->create($viewer->playerId)->consume()->isAccepted() === false) {
            $toast = 'reactions.too_many';
            $toastType = 'warning';
        } else {
            $before = $kind === ReactionKind::Want ? ($this->getResultReactions->countsFor([$result->timeId], $viewer->playerId)[strtolower($result->timeId)] ?? null) : null;

            $this->messageBus->dispatch(new SetResultReaction(
                playerId: $viewer->playerId,
                solvingTimeId: $result->timeId,
                kind: $kind,
                on: $on,
                // Undo of "Removed from your wishlist": the entry comes back as it was
                removeOnCollectionAdd: $request->request->has('keep') ? $request->request->getString('keep') === '1' : null,
                withWantReaction: $request->request->getString('with_reaction', '1') === '1',
            ));

            if ($kind === ReactionKind::Want) {
                if ($on) {
                    $toast = 'reactions.added_wishlist';
                } elseif ($before !== null && $before->wished) {
                    $toast = 'reactions.removed_wishlist';
                    $undo = [
                        'keep' => $before->wishRemoveOnCollectionAdd === false ? '0' : '1',
                        'with_reaction' => $before->wantedHere ? '1' : '0',
                    ];
                }
            }
        }

        $counts = $this->getResultReactions->countsFor([$result->timeId], $viewer->playerId)[strtolower($result->timeId)] ?? null;

        if (str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html') === false) {
            $back = ReturnUrl::tryFrom($request->request->getString('return'));

            return $this->redirect($back !== null ? (string) $back : $this->generateUrl('puzzle_result_detail', ['timeId' => $result->timeId]), Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('result_social/_react.stream.html.twig', [
            'result' => $result,
            'counts' => $counts,
            'toast' => $toast,
            'toast_type' => $toastType,
            'undo' => $undo,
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
