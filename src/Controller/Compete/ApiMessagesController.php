<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Query\GetOnlineMessages;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The messages the holder of a personal link may read (docs/features/online-competitions/venue-parts.md §0 "New reads",
 * §2 "A host's message") - `GET /api/compete/{token}/messages?after=<message id>` → `{serverNowMs, roundId, messages:
 * [{id, text, atMs}], more, mine: [{id, kind, claimedMs, receivedMs, read, handled}]}` (GetOnlineMessages): the hosts'
 * messages to everybody in the link's round - without a name of anybody - and the participant's own messages to the
 * hosts. Personal and stateless: the personal link is the right (OnlineParticipantApi, its limits), the link's round
 * comes from OnlineAccessLight's cache (no statement for the link), the messages from two statements.
 *
 * While the page stays with a round that is over (README §5.4 "After a round") the answer also has `next`, the same of the
 * round that is next for them (`roundId`, messages, more, mine), after its own `nextAfter=` - each round numbers its messages
 * itself: two statements more, only then.
 *
 * The page reads it on the data-free `online.message` signal (spread over 2 s, at most once per 3 s) and every 20 s
 * without a live stream (assets/online/messages_panel.js). `{messages: [], …}` with `roundId: null` without a round.
 */
final class ApiMessagesController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly GetOnlineMessages $getOnlineMessages,
    ) {
    }

    #[Route(path: '/api/compete/{token}/messages', name: 'compete_api_messages', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $access = $this->onlineAccessLight->forToken($token);
        } catch (OnlineLinkNotFound) {
            return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
        }

        if ($access->roundId === null) {
            return $this->api->json(['roundId' => null, 'messages' => [], 'more' => false, 'mine' => []]);
        }

        $after = $request->query->getString('after');
        $answer = [
            'roundId' => $access->roundId,
            ...$this->getOnlineMessages->forParticipant($access->roundId, $access->participantId, $after === '' ? null : $after),
        ];

        // The page stays with a round that is over: what the hosts of the next one say is theirs already
        if ($access->nextRoundId !== null) {
            $nextAfter = $request->query->getString('nextAfter');
            $answer['next'] = [
                'roundId' => $access->nextRoundId,
                ...$this->getOnlineMessages->forParticipant($access->nextRoundId, $access->participantId, $nextAfter === '' ? null : $nextAfter),
            ];
        }

        return $this->api->json($answer);
    }
}
