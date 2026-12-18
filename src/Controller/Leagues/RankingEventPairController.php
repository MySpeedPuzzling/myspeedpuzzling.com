<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\AnswerRankingEventPair;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An event that came from two sources: one event or two, and whose points count.
 */
final class RankingEventPairController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/akce-dvakrat/{pairId}',
            'en' => '/en/manage-ranking/{leagueId}/events-twice/{pairId}',
            'es' => '/es/manage-ranking/{leagueId}/events-twice/{pairId}',
            'ja' => '/ja/manage-ranking/{leagueId}/events-twice/{pairId}',
            'fr' => '/fr/manage-ranking/{leagueId}/events-twice/{pairId}',
            'de' => '/de/manage-ranking/{leagueId}/events-twice/{pairId}',
        ],
        name: 'ranking_event_pair',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'pairId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $pairId): Response
    {
        $this->posted($request, $leagueId);
        $answer = RankingPairAnswer::tryFrom($request->request->getString('answer'));

        if ($answer !== null) {
            $this->change(new AnswerRankingEventPair($leagueId, $pairId, $answer), $leagueId, 'league_ranking.flash.answered');
        }

        return $this->to('ranking_import', $leagueId);
    }
}
