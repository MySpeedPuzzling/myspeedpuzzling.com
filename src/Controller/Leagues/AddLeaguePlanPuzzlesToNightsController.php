<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleFormatRefused;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanPages;
use SpeedPuzzling\Web\Services\SecretPuzzleKeptMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add the puzzles to the nights": every night the page said lacks a planned puzzle and the organiser may edit. A night
 * that refuses (a secret puzzle, online timing) leaves all of them as they were and says why.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddLeaguePlanPuzzlesToNightsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanPages $pages,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly SecretPuzzleKeptMessage $secretPuzzleKeptMessage,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/plan-puzzli/vecery',
            'en' => '/en/manage-league/{leagueId}/puzzle-plan/nights',
            'es' => '/es/manage-league/{leagueId}/puzzle-plan/nights',
            'ja' => '/ja/manage-league/{leagueId}/puzzle-plan/nights',
            'fr' => '/fr/manage-league/{leagueId}/puzzle-plan/nights',
            'de' => '/de/manage-league/{leagueId}/puzzle-plan/nights',
        ],
        name: 'league_puzzle_plan_nights',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $plan = $this->pages->planForChange($request, $leagueId);
        $nights = [];

        foreach (array_keys($plan->nightsToPrepare) as $roundId) {
            if ($plan->nights[$roundId]->mayEdit) {
                $nights[(string) $roundId] = $plan->nights[$roundId]->competitionId;
            }
        }

        if ($nights !== []) {
            try {
                $this->messageBus->dispatch(new AddLeaguePlanPuzzlesToNights($plan->leagueId, $nights, $this->pages->viewerId()));
            } catch (PuzzleIsStillSecret $secret) {
                $shown = $this->pages->plan($leagueId);

                // A secret puzzle is its letter here, for everybody (LeaguePuzzlePlanPuzzle)
                return $this->pages->page($shown, $secret->keptBy !== null
                    ? $this->secretPuzzleKeptMessage->forViewer($secret->keptBy, $this->pages->viewerId(), $shown->labelOf($secret->puzzleId) ?? '?')
                    : $this->translator->trans('league_manage.puzzle_plan.error.secret'));
            } catch (PuzzleHiddenByHand | SecretPuzzlesWouldBeRevealed) {
                return $this->pages->page($this->pages->plan($leagueId), $this->translator->trans('league_manage.puzzle_plan.error.secret'));
            } catch (RoundPuzzleFormatRefused $refused) {
                return $this->pages->page($this->pages->plan($leagueId), $this->translator->trans($refused->translationKey(), $refused->translationParameters()));
            } catch (LeagueInputRefused) {
                return $this->pages->page($this->pages->plan($leagueId), $this->translator->trans('league_manage.puzzle_plan.error.changed'));
            }

            // The public page's "Puzzles this season" follows the nights
            $this->leagueLiveUpdates->changed($plan->leagueId);
        }

        return $this->pages->back($plan->leagueId);
    }
}
