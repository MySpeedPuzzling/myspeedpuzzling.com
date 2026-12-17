<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Takes the imported lines of one person out - somebody who asked not to be listed, for example.
 */
final class RankingPersonRemoveImportedController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/odebrat-body',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/remove-points',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/remove-points',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/remove-points',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/remove-points',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/remove-points',
        ],
        name: 'ranking_person_remove_imported',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $league = $this->posted($request, $leagueId);
        $this->change(new RemoveRankingImportedPoints($leagueId, $personId), $leagueId, 'league_ranking.flash.imported_removed');

        try {
            $this->rankings->person($league, $personId);
        } catch (RankingPersonNotFound) {
            return $this->to('ranking_people', $leagueId);
        }

        return $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
