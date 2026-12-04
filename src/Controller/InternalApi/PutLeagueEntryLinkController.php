<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The override of ONE entry ("Counts for team …" - LinkLeagueEntry; docs/features/internal-api.md "Leagues"): `entry`
 * ("team:<id>" | "participant_round:<id>"), `entrantId` (null = "not in this league"), `substitute`, `weekId` (the
 * week a make-up counts for; null = its round's week). It beats every participant-level rule. DELETE clears it.
 * Answers the stored overrides.
 */
final class PutLeagueEntryLinkController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entry-links',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT', 'DELETE'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $body = InternalApiJsonBody::parse($request);
        $clear = $request->isMethod('DELETE');
        $input = new InternalApiInput($body, $clear ? ['entry'] : ['entry', 'entrantId', 'substitute', 'weekId']);

        if (!$clear && !$input->has('entrantId')) {
            $input->addError('entrantId', 'is required - a team id, or null for "not in this league".');
        }

        $entrantId = $input->id('entrantId');
        $substitute = $input->bool('substitute') ?? false;
        $weekId = $input->id('weekId');
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new LinkLeagueEntry(
            leagueId: $leagueId,
            entry: LeagueApiBody::entry($body['entry'] ?? null, 'entry'),
            entrantId: $entrantId,
            substitute: $substitute,
            weekId: $weekId,
            clear: $clear,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse(['leagueId' => $leagueId, 'entryLinks' => $this->reader->entryLinks($this->reader->get($leagueId))]);
    }
}
