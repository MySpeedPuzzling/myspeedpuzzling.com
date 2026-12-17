<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Message\AnswerRankingWho;
use SpeedPuzzling\Web\Query\GetRankingQuestions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Who is who?": the lines that count for nobody until the organiser says whose they are, several at once, and the people whose
 * name turned out to be shared.
 */
final class RankingWhoController extends RankingController
{
    public const string SOMEBODY_ELSE = 'new';

    public function __construct(
        private readonly GetRankingQuestions $getRankingQuestions,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-zebricku/{leagueId}/kdo-je-kdo',
            'en' => '/en/manage-ranking/{leagueId}/who-is-who',
            'es' => '/es/manage-ranking/{leagueId}/who-is-who',
            'ja' => '/ja/manage-ranking/{leagueId}/who-is-who',
            'fr' => '/fr/manage-ranking/{leagueId}/who-is-who',
            'de' => '/de/manage-ranking/{leagueId}/who-is-who',
        ],
        name: 'ranking_who',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $league = $request->isMethod('POST') ? $this->posted($request, $leagueId) : $this->editable($leagueId);

        if ($request->isMethod('POST')) {
            $answers = [];

            foreach ($request->request->all('who') as $lineId => $answer) {
                if (is_string($answer) && $answer !== '') {
                    $answers[(string) $lineId] = $answer === self::SOMEBODY_ELSE ? null : $answer;
                }
            }

            if ($answers === []) {
                $this->addFlash('warning', $this->translator->trans('league_ranking.errors.nothing_answered'));
            } else {
                try {
                    $this->change(new AnswerRankingWho($leagueId, $answers), $leagueId, 'league_ranking.flash.answered');
                } catch (RankingPeopleNotOne $refused) {
                    $this->addFlash('warning', $this->translator->trans('league_ranking.errors.' . $refused->reason));
                }
            }

            return $this->to('ranking_who', $leagueId);
        }

        return $this->page('who.html.twig', $league, [
            'questions' => $this->getRankingQuestions->of($league->id->toString()),
            'to_review' => $this->getRankingQuestions->toReview($league->id->toString()),
            'somebody_else' => self::SOMEBODY_ELSE,
        ]);
    }
}
