<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may use a stage's JSON endpoints (venue-parts.md §3): the event's hosts - COMPETITION_EDIT and ONLINE_ROUNDS_MANAGE,
 * signed in - and for a write the stateless CSRF header of the official results API (`official_results`). Answers like
 * OfficialResultsApi: `sign_in_required` 401, `forbidden` 403, `invalid_csrf_token` 403; never cached.
 */
final readonly class StageHostApi
{
    public function __construct(
        private OfficialResultsApi $officialResultsApi,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @return string|JsonResponse the host's player id, or the answer to give
     */
    public function authorise(Request $request, string $competitionId, bool $write, bool $json = true): string|JsonResponse
    {
        $playerId = $this->officialResultsApi->authorise($request, $competitionId, $write && $json, OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE);

        if ($playerId instanceof JsonResponse) {
            return $playerId;
        }

        if ($this->authorizationChecker->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            return OfficialResultsApi::error('forbidden', JsonResponse::HTTP_FORBIDDEN);
        }

        // A write that is no JSON (the slides' upload): the header still
        if ($write && $json === false && $this->officialResultsApi->hasValidCsrfHeader($request) === false) {
            return OfficialResultsApi::error('invalid_csrf_token', JsonResponse::HTTP_FORBIDDEN);
        }

        return $playerId;
    }
}
