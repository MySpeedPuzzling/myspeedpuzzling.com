<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\BringBackRankingPerson;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Somebody whose brought points were removed may come with the next list again.
 */
final class RankingPersonBringBackController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/body/vratit/{takenOutId}',
            'en' => '/en/manage-ranking/{leagueId}/points/bring-back/{takenOutId}',
            'es' => '/es/manage-ranking/{leagueId}/points/bring-back/{takenOutId}',
            'ja' => '/ja/manage-ranking/{leagueId}/points/bring-back/{takenOutId}',
            'fr' => '/fr/manage-ranking/{leagueId}/points/bring-back/{takenOutId}',
            'de' => '/de/manage-ranking/{leagueId}/points/bring-back/{takenOutId}',
        ],
        name: 'ranking_person_bring_back',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'takenOutId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $takenOutId): Response
    {
        $this->posted($request, $leagueId);
        $this->change(new BringBackRankingPerson($leagueId, $takenOutId), $leagueId, 'league_ranking.flash.brought_back');
        $preview = $request->request->getString('preview');

        // "Let them in" on a list's preview: back to it, read again
        if (preg_match('/^' . LeagueRosterPreviewController::TOKEN_REQUIREMENT . '$/', $preview) === 1) {
            return $this->to('ranking_import_preview', $leagueId, ['token' => $preview]);
        }

        return $this->to('ranking_import', $leagueId);
    }
}
