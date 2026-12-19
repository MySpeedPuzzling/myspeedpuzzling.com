<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Message\SendOnlineMessageToHosts;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMessageSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A puzzler's message to the hosts (docs/features/online-competitions/venue-parts.md §2 "Message the hosts"):
 * `POST /api/compete/{token}/messages` `{id, roundId, kind: done|problem|text, text, claimedMs}` → `{id, sent: true}`,
 * or `{id, sent: false, refused: <reason>}` (OnlineMessageRefused - answered 200 like a refused event, so a refusal is
 * no connection trouble on the page; `too_many_now` = keep it and try later). From any device that opened the personal
 * link - no device, no video, no entry needed. `roundId` = the round the page showed at the tap, when it is one of the
 * event's online rounds (a message kept offline arrives after the page moved on), else the link's round now.
 *
 * It never creates a result (SendOnlineMessageToHostsHandler). Limited per link like event batches, besides the
 * handler's own per participant and round. A new message tells the hosts' list after the commit (OnlineMessageSignal).
 */
final class ApiSendMessageController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineMessageSignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/messages', name: 'compete_api_send_message', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token) ?? $this->api->admitEvents($token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $id = $body['id'] ?? null;
        $kind = $body['kind'] ?? null;
        $text = $body['text'] ?? null;
        $claimedMs = $body['claimedMs'] ?? null;

        if (!is_string($id) || !is_string($kind) || ($text !== null && !is_string($text)) || ($claimedMs !== null && !is_int($claimedMs))) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $asked = is_string($body['roundId'] ?? null) ? strtolower($body['roundId']) : null;
        $roundId = $asked !== null && in_array($asked, array_map(strtolower(...), $access->onlineRoundIds), true)
            ? $asked
            : $access->round?->id->toString();

        if ($roundId === null) {
            return $this->api->json(['id' => $id, 'sent' => false, 'refused' => 'not_in_round']);
        }

        $entryId = $access->entry !== null && $access->round?->id->toString() === $roundId ? $access->entry->id->toString() : null;

        try {
            $new = $this->messageBus->dispatch(new SendOnlineMessageToHosts(
                messageId: $id,
                competitionId: $access->competition->id->toString(),
                roundId: $roundId,
                participantId: $access->participant->id->toString(),
                entryId: $entryId,
                kind: $kind,
                text: $text,
                claimedMs: $claimedMs,
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineMessageRefused) {
                return $this->api->json(['id' => $id, 'sent' => false, 'refused' => $previous->reason]);
            }

            if ($previous instanceof CompetitionParticipantNotFound) {
                return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
            }

            throw $failed;
        }

        if ($new === true) {
            $this->signal->toHosts($roundId);
        }

        return $this->api->json(['id' => strtolower($id), 'sent' => true]);
    }
}
