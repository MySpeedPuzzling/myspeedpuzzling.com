<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use SpeedPuzzling\Web\Value\League\LeaguePuzzleSetEntry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Puzzles and copies" of the puzzle plan: one set for the whole league or one per division, 0 copies = not in the set.
 * With `plan` the empty places are filled right away - the first "Make the plan" is one click.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SaveLeaguePuzzleSetsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanPages $pages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/sady',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/sets',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/sets',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/sets',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/sets',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/sets',
        ],
        name: 'league_puzzle_plan_sets',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->planForChange($request, $leagueId);
        $entries = self::entries($plan, $request);

        if ($entries === []) {
            return $this->pages->page($plan, $this->translator->trans('league_manage.puzzle_plan.error.no_puzzles'));
        }

        try {
            $this->messageBus->dispatch(new SetLeaguePuzzleSets($plan->leagueId, $entries));
        } catch (LeagueInputRefused) {
            // The nights or divisions changed since the page was read: show what is saved
            return $this->pages->page($this->pages->plan($leagueId), $this->translator->trans('league_manage.puzzle_plan.error.changed'));
        }

        if ($request->request->getBoolean('plan')) {
            $this->messageBus->dispatch(new PlanLeaguePuzzles($plan->leagueId, random_int(1, PHP_INT_MAX)));
        }

        return $this->pages->back($plan->leagueId);
    }

    /**
     * Only puzzles the page offered, by their keys.
     *
     * @return list<LeaguePuzzleSetEntry>
     */
    private static function entries(LeaguePuzzlePlan $plan, Request $request): array
    {
        $wholeLeague = $plan->divisions === [] || $request->request->getString('mode') !== 'divisions';
        $sets = $wholeLeague === $plan->wholeLeague ? $plan->sets : $plan->otherSets;
        $copies = $request->request->all('copies');
        $entries = [];

        foreach ($sets as $setKey => $set) {
            $ofSet = $copies[$setKey !== '' ? $setKey : 'league'] ?? null;

            foreach ([...$set->puzzles, ...$set->others] as $puzzle) {
                $count = is_array($ofSet) ? $ofSet[$puzzle->key] ?? null : null;

                if (is_string($count) && ctype_digit($count) && (int) $count > 0) {
                    $entries[] = new LeaguePuzzleSetEntry($set->divisionId, $puzzle->id, min((int) $count, LeaguePuzzleSetItem::MAX_COPIES));
                }
            }
        }

        return $entries;
    }
}
