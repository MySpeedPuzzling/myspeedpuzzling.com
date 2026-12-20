<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Query\GetRankingToDo;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The organiser's front page of a ranking over time: what waits for an answer, where the points come from, the top of the
 * table as it stands.
 */
final class RankingManageController extends RankingController
{
    public function __construct(
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
        private readonly GetRankingToDo $getRankingToDo,
        private readonly RankingReader $rankingReader,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}',
            'en' => '/en/manage-ranking/{leagueId}',
            'es' => '/es/manage-ranking/{leagueId}',
            'ja' => '/ja/manage-ranking/{leagueId}',
            'fr' => '/fr/manage-ranking/{leagueId}',
            'de' => '/de/manage-ranking/{leagueId}',
        ],
        name: 'ranking_manage',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $league = $this->editable($leagueId);
        $head = $this->getLeaguePublicHead->byId($league->id->toString());
        assert($head->ranking !== null);

        return $this->page('manage.html.twig', $league, [
            'todo' => $this->getRankingToDo->of($head->id),
            'imports' => $this->rankings->imports($league),
            'public_head' => $head,
            'view' => $this->rankingReader->view($head->id, $head->ranking, null, asOrganiser: true),
        ]);
    }
}
