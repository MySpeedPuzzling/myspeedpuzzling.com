<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The lounge's writes on a personal link (venue-parts.md §4) share this: the link's limits (OnlineParticipantApi - the
 * events' bucket for writes), its access, its lounge day - `{refused: "no_lounge"}` without an online round - and a
 * dispatch whose LoungeRefused becomes `{…, refused: <reason>}` answered 200 (no connection trouble on the page).
 */
final readonly class LoungeParticipantApi
{
    public function __construct(
        private OnlineParticipantApi $api,
        private LoungeAccess $loungeAccess,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @return array{OnlineAccessContext, LoungeDay, array<string, mixed>}|JsonResponse
     */
    public function write(Request $request, string $token): array|JsonResponse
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

        $day = $this->loungeAccess->dayOf($access);

        if ($day === null) {
            return $this->api->json(['done' => false, 'refused' => 'no_lounge']);
        }

        return [$access, $day, $body];
    }

    /**
     * @param array<string, mixed> $answer what a refusal answers besides `done: false, refused`
     */
    public function dispatch(object $message, array $answer = []): mixed
    {
        try {
            return $this->messageBus->dispatch($message)->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof LoungeRefused) {
                return $this->api->json([...$answer, 'done' => false, 'refused' => $previous->reason]);
            }

            if ($previous instanceof OnlineMessageNotFound) {
                return $this->api->json([...$answer, 'done' => false, 'refused' => 'not_found']);
            }

            if ($previous instanceof CompetitionParticipantNotFound || $previous instanceof CompetitionRoundNotFound) {
                return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
            }

            throw $failed;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function json(array $data): JsonResponse
    {
        return $this->api->json($data);
    }

    public function error(string $error, int $status): JsonResponse
    {
        return $this->api->error($error, $status);
    }
}
