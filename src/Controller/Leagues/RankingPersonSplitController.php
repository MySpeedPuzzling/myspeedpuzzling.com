<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SplitRankingPerson;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "These are somebody else's": the ticked lines leave this person and make a new one.
 */
final class RankingPersonSplitController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/rozdelit',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/split',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/split',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/split',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/split',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/split',
        ],
        name: 'ranking_person_split',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);
        $lines = array_values(array_filter($request->request->all('points'), is_string(...)));

        if ($lines === []) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.errors.nothing_ticked'));
        } else {
            $this->change(new SplitRankingPerson($leagueId, $personId, $lines), $leagueId, 'league_ranking.flash.split');
        }

        return $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
