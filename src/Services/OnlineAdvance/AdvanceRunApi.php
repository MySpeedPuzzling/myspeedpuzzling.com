<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\AdvanceRunAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The shared part of the requests of a solve recorded in advance (`/api/compete/{token}/advance/{roundId}…`,
 * docs/features/online-competitions/venue-parts.md §7): the personal link's rules (OnlineParticipantApi), then whether the
 * round is open for this person. A round without it, one the person may not solve in advance and an id that is none answer
 * the very same `unknown_round` 404 - nobody learns that the feature is used.
 */
final readonly class AdvanceRunApi
{
    public function __construct(
        private OnlineParticipantApi $api,
        private OnlineRoundRepository $onlineRoundRepository,
        private AdvanceSolving $advanceSolving,
        private AdvanceRunState $advanceRunState,
    ) {
    }

    public function admit(Request $request, string $token, string $roundId, bool $withBody = true): AdvanceRunAccess|JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $onlineRound = CanonicalUuid::isValid($roundId) ? $this->onlineRoundRepository->ofRound(strtolower($roundId)) : null;

        if (
            $onlineRound === null
            || $onlineRound->round->competition->id->equals($access->competition->id) === false
            || $this->advanceSolving->isKnownTo($onlineRound, $access->participant) === false
        ) {
            return $this->api->error('unknown_round', JsonResponse::HTTP_NOT_FOUND);
        }

        $body = $withBody ? $this->api->body($request) : [];

        if ($body instanceof JsonResponse) {
            return $body;
        }

        return new AdvanceRunAccess($access, $access->participant, $onlineRound, $access->competition->id->toString(), $onlineRound->round->id->toString(), $body);
    }

    public function state(AdvanceRunAccess $access): JsonResponse
    {
        return $this->api->json($this->advanceRunState->of($access->onlineRound, $access->participant));
    }

    /**
     * A refusal of a handler: its reason, and the state as it is now - the page shows what is true
     */
    public function refused(AdvanceRunAccess $access, OnlineAdvanceRefused|OnlineAdvanceRunNotFound $refused): JsonResponse
    {
        return $this->api->json([
            'error' => $refused instanceof OnlineAdvanceRefused ? $refused->reason : 'unknown_run',
            'state' => $this->advanceRunState->of($access->onlineRound, $access->participant),
        ], JsonResponse::HTTP_CONFLICT);
    }

    public function notOffered(): JsonResponse
    {
        return $this->api->error('not_offered', JsonResponse::HTTP_FORBIDDEN);
    }

    public function invalid(): JsonResponse
    {
        return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
    }
}
