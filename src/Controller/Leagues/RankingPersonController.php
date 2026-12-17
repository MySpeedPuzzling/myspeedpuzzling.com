<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One person of a ranking over time, for its organiser: every line with how it got here, and what can be put right.
 */
final class RankingPersonController extends RankingController
{
    public function __construct(
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
        private readonly RankingReader $rankingReader,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}',
        ],
        name: 'ranking_person',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $league = $this->editable($leagueId);
        $person = $this->rankings->person($league, $personId);
        $head = $this->getLeaguePublicHead->byId($league->id->toString());
        assert($head->ranking !== null);
        $lines = $this->rankingReader->lines($head->id, $head->ranking, $person->id->toString(), asOrganiser: true);
        $view = $this->rankingReader->view($head->id, $head->ranking, null, asOrganiser: true);

        $takenBy = $request->query->getString('taken');
        $takenBy = $takenBy !== '' && $person->player === null ? $this->rankings->people($league)[$takenBy] ?? null : null;

        return $this->page('person.html.twig', $league, [
            'person' => $person,
            // Whose the account is that the organiser wanted to connect here
            'taken_by' => $takenBy?->player !== null ? $takenBy : null,
            'taken_by_row' => $takenBy !== null ? $view->find($takenBy->id->toString()) : null,
            'in_table' => $view->find($person->id->toString()),
            'lines' => $lines,
            'rules' => $view->rules,
            'by_name' => count(array_filter($lines, static fn ($line): bool => $line->match === RankingMatch::Name)),
            'imported' => count(array_filter($lines, static fn ($line): bool => $line->imported)),
        ]);
    }
}
