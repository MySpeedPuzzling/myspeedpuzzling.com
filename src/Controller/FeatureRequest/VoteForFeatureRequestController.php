<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\FeatureRequest;

use SpeedPuzzling\Web\Exceptions\CanNotVoteForNonOpenFeatureRequest;
use SpeedPuzzling\Web\Exceptions\CanNotVoteForOwnFeatureRequest;
use SpeedPuzzling\Web\Exceptions\VoteLimitReached;
use SpeedPuzzling\Web\Message\VoteForFeatureRequest;
use SpeedPuzzling\Web\Query\GetFeatureRequestDetail;
use SpeedPuzzling\Web\Query\GetPlayerVoteCountThisMonth;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class VoteForFeatureRequestController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetFeatureRequestDetail $getFeatureRequestDetail,
        readonly private GetPlayerVoteCountThisMonth $getPlayerVoteCountThisMonth,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/navrhy-funkci/{featureRequestId}/hlasovat',
            'en' => '/en/feature-requests/{featureRequestId}/vote',
            'es' => '/es/feature-requests/{featureRequestId}/vote',
            'ja' => '/ja/feature-requests/{featureRequestId}/vote',
            'fr' => '/fr/feature-requests/{featureRequestId}/vote',
            'de' => '/de/feature-requests/{featureRequestId}/vote',
        ],
        name: 'feature_request_vote',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $featureRequestId, Request $request): Response
    {
        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        [$messageType, $message] = $this->vote($featureRequestId, $loggedPlayer);

        // Turbo asks for a stream: the vote is counted where it stands, nothing else on the page moves
        if ($request->request->has('in_place') && str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html')) {
            $response = $this->render('feature_request/_vote.stream.html.twig', [
                'request' => $this->getFeatureRequestDetail->byId($featureRequestId),
                'votes_used' => ($this->getPlayerVoteCountThisMonth)($loggedPlayer->playerId),
                'message' => $message,
                'message_type' => $messageType,
            ]);
            $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }

        $this->addFlash($messageType, $message);

        return $this->redirect($request->headers->get('referer', $this->generateUrl('feature_request_detail', ['featureRequestId' => $featureRequestId])));
    }

    /**
     * @return array{'success'|'warning', string} the type of the message and its words
     */
    private function vote(string $featureRequestId, PlayerProfile $voter): array
    {
        if ($voter->activeMembership === false) {
            return ['warning', $this->translator->trans('feature_requests.membership_required')];
        }

        try {
            $this->messageBus->dispatch(new VoteForFeatureRequest(
                voterId: $voter->playerId,
                featureRequestId: $featureRequestId,
            ));
        } catch (HandlerFailedException $e) {
            $refusal = $e->getPrevious();

            return ['warning', match (true) {
                $refusal instanceof CanNotVoteForNonOpenFeatureRequest => $this->translator->trans('feature_requests.cannot_vote_non_open'),
                $refusal instanceof CanNotVoteForOwnFeatureRequest => $this->translator->trans('feature_requests.cannot_vote_own'),
                $refusal instanceof VoteLimitReached => $this->translator->trans('feature_requests.vote_limit_reached', ['%count%' => 3]),
                default => throw $e,
            }];
        }

        return ['success', $this->translator->trans('feature_requests.vote_submitted')];
    }
}
