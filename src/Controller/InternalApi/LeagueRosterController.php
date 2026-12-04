<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\InternalApi\LeagueRosterApi;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An uploaded league roster (docs/features/internal-api.md "Leagues"): `GET` = its preview (every team with its
 * status, division, venue event, side and nights, what each venue's participant list gets, `fingerprint`); `PUT
 * …/choices` = the organiser's choices ({"tickets", "teams", "orders"} - LeagueRosterApi::saveChoices()) and answers
 * the new preview; `DELETE` = discard it (204). 404 `roster_gone` once it was imported, discarded or pruned.
 */
final class LeagueRosterController extends AbstractController
{
    public function __construct(
        private readonly LeagueApiReader $reader,
        private readonly LeagueRosterApi $rosterApi,
        private readonly ParticipantImportStash $stash,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/roster/{token}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => '[0-9a-f]{32}'],
        methods: ['GET', 'DELETE'],
    )]
    #[Route(
        path: '/internal-api/leagues/{leagueId}/roster/{token}/choices',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'token' => '[0-9a-f]{32}'],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, string $token, Request $request): Response
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $roster = $this->rosterApi->roster($leagueId, $token);

        if ($roster === null) {
            return LeagueApiRefusal::refused(Response::HTTP_NOT_FOUND, 'roster_gone', 'No such roster upload - imported, discarded or older than 24 hours. Upload it again.');
        }

        if ($request->isMethod('DELETE')) {
            $this->stash->discard($token, ParticipantImportStash::leagueScope($leagueId));

            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        if ($request->isMethod('PUT')) {
            $body = InternalApiJsonBody::parse($request);
            (new InternalApiInput($body, ['tickets', 'teams', 'orders']))->throwIfInvalid();
            $this->rosterApi->saveChoices($leagueId, $token, $roster, $body);
        }

        return new JsonResponse($this->rosterApi->preview($leagueId, $token, $roster, $this->rosterApi->plan($leagueId, $token, $roster)));
    }
}
