<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The puzzle plan on paper: a page per night - team and puzzle with its picture - the season on one page
 * (`part=season`), or a card per team and night to put on its box (`part=cards`: 8 to a page, `paper` = letter / a4,
 * proposed by the language - US Letter in English; `order` = puzzle (then team) or team). `week` = one week only;
 * without it the nights still to come, `all` = every night.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PrintLeaguePuzzlePlanController extends AbstractController
{
    /** The sheets the cards are laid out for, 8 to each */
    public const array PAPERS = ['letter', 'a4'];

    public function __construct(
        private readonly LeaguePuzzlePlanPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/tisk',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/print',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/print',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/print',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/print',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/print',
        ],
        name: 'league_puzzle_plan_print',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->plan($leagueId);
        $weekId = strtolower($request->query->getString('week'));
        $part = $request->query->getString('part');
        $paper = $request->query->getString('paper');

        return LeaguePuzzlePlanPages::private($this->render('league_manage/puzzle_plan_print.html.twig', [
            'plan' => $plan,
            'blocks' => $plan->blocks(),
            'season' => $part === 'season',
            'cards' => $part === 'cards',
            'paper' => in_array($paper, self::PAPERS, true) ? $paper : self::paperOf($request->getLocale()),
            'order' => $request->query->getString('order') === 'team' ? 'team' : 'puzzle',
            'all' => $request->query->getBoolean('all'),
            'week_id' => isset($plan->weeks[$weekId]) ? $weekId : null,
        ]));
    }

    /**
     * The paper people of that language most likely have: US Letter in English (the US and Canada), A4 elsewhere
     */
    public static function paperOf(string $locale): string
    {
        return $locale === 'en' ? 'letter' : 'a4';
    }
}
