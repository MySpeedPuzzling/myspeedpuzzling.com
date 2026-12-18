<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\RankingAccountTaken;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The person's MySpeedPuzzling account, by its code. Somebody else of the ranking may have it already -
 * then the page says who, and the organiser decides whether the two are one.
 */
final class RankingPersonConnectController extends RankingController
{
    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/lide/{personId}/propojit',
            'en' => '/en/manage-ranking/{leagueId}/people/{personId}/connect',
            'es' => '/es/manage-ranking/{leagueId}/people/{personId}/connect',
            'ja' => '/ja/manage-ranking/{leagueId}/people/{personId}/connect',
            'fr' => '/fr/manage-ranking/{leagueId}/people/{personId}/connect',
            'de' => '/de/manage-ranking/{leagueId}/people/{personId}/connect',
        ],
        name: 'ranking_person_connect',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'personId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId, string $personId): Response
    {
        $this->posted($request, $leagueId);
        $code = strtoupper(ltrim(trim($request->request->getString('code')), '#'));

        try {
            $this->change(new ConnectRankingPerson($leagueId, $personId, $code), $leagueId, 'league_ranking.flash.connected');
        } catch (RankingAccountTaken $taken) {
            return $this->to('ranking_person', $leagueId, ['personId' => $personId, 'taken' => $taken->personId]);
        } catch (PlayerNotFound) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.errors.unknown_code', ['%code%' => mb_substr($code, 0, 20)]));
        } catch (RankingPeopleNotOne $refused) {
            $this->addFlash('warning', $this->translator->trans('league_ranking.errors.' . $refused->reason));
        }

        return $this->to('ranking_person', $leagueId, ['personId' => $personId]);
    }
}
