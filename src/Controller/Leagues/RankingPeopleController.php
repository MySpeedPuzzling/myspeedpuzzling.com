<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Query\GetRankingTable;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingReader;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Everybody in a ranking over time, for its organiser: find somebody, and with `?merge=` choose who is the same person.
 */
final class RankingPeopleController extends RankingController
{
    private const int SHOWN = 200;
    private const int SHOWN_TO_MERGE = 30;

    public function __construct(
        private readonly GetLeaguePublicHead $getLeaguePublicHead,
        private readonly GetRankingTable $getRankingTable,
        private readonly RankingReader $rankingReader,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide',
            'en' => '/en/manage-ranking/{leagueId}/people',
            'es' => '/es/manage-ranking/{leagueId}/people',
            'ja' => '/ja/manage-ranking/{leagueId}/people',
            'fr' => '/fr/manage-ranking/{leagueId}/people',
            'de' => '/de/manage-ranking/{leagueId}/people',
        ],
        name: 'ranking_people',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $league = $this->editable($leagueId);
        $head = $this->getLeaguePublicHead->byId($league->id->toString());
        assert($head->ranking !== null);
        $mergeId = $request->query->getString('merge');
        $merge = $mergeId !== '' ? $this->rankings->person($league, $mergeId) : null;
        $query = trim($request->query->getString('q'));
        $wanted = SearchText::fold($query);
        $everybody = $this->getRankingTable->people($head->id, withImported: true);
        $view = $this->rankingReader->viewOf($everybody, $head->ranking, null, asGuest: false, asOrganiser: true);
        $people = [];

        foreach ([...$view->ranked, ...$view->notRanked] as $person) {
            $people[$person->personId] = ['id' => $person->personId, 'name' => $person->name, 'country' => $person->country, 'row' => $person->row, 'lines' => 0];
        }

        foreach ($everybody as $person) {
            $people[$person['personId']] ??= ['id' => $person['personId'], 'name' => $person['shownName'] ?? $person['name'], 'country' => $person['country'], 'row' => null, 'lines' => 0];
            $people[$person['personId']]['lines'] = count($person['lines']);
        }

        $people = array_values(array_filter($people, static fn (array $person): bool => $person['id'] !== $merge?->id->toString() && ($wanted === '' || str_contains(SearchText::fold($person['name']), $wanted))));

        if ($merge !== null) {
            $like = SearchText::fold($merge->shownName ?? $merge->name);
            usort($people, static fn (array $a, array $b): int => similar_text(SearchText::fold($b['name']), $like) / max(1, mb_strlen($b['name'])) <=> similar_text(SearchText::fold($a['name']), $like) / max(1, mb_strlen($a['name'])));
        }

        return $this->page('people.html.twig', $league, [
            'people' => array_slice($people, 0, $merge !== null ? self::SHOWN_TO_MERGE : self::SHOWN),
            'found' => count($people),
            'query' => $query,
            'merge' => $merge,
        ]);
    }
}
