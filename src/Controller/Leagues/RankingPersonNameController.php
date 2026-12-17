<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The name a person is shown under - for two people of one name, or a name that was typed wrong.
 */
final class RankingPersonNameController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/jmeno',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/name',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/name',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/name',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/name',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/name',
        ],
        name: 'ranking_person_name',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);
        $name = trim($request->request->getString('name'));
        $this->change(new NameRankingPerson($leagueId, $personId, $name !== '' ? $name : null), $leagueId, 'league_ranking.flash.named');

        return $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
