<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueDivisionPuzzleChoice;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's "Puzzles this season" (league-division-puzzles, a tab of its own): every puzzle of the league's nights
 * the organiser view shows, one select per division - "Automatic (shown / not shown / not assigned yet)" = what
 * LeagueDivisionPuzzles decides now from the nights and the results, "Shown" / "Not shown" = the organiser's choice
 * that wins - and the switch for the fastest teams under each puzzle on the public page. One save
 * (SetLeagueDivisionPuzzles - every pair of the page, automatic = cleared), 303 on success, 422 with the refusal.
 * Organiser-only: noindex, never cached.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeaguePuzzlesController extends AbstractController
{
    public const string AUTOMATIC = 'auto';
    public const string SHOWN = 'shown';
    public const string NOT_SHOWN = 'not_shown';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueReader $leagueReader,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/puzzle',
            'en' => '/en/manage-league/{leagueId}/puzzles',
            'es' => '/es/manage-league/{leagueId}/puzzles',
            'ja' => '/ja/manage-league/{leagueId}/puzzles',
            'fr' => '/fr/manage-league/{leagueId}/puzzles',
            'de' => '/de/manage-league/{leagueId}/puzzles',
        ],
        name: 'league_puzzles',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $view = $this->leagueReader->organiserView($leagueId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
        $error = null;
        $posted = [];
        $showTopTimes = $view->puzzles->showTopTimes;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('league-puzzles-' . $leagueId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $submitted = $request->request->all('choices');
            $choices = [];

            // Only the pairs this page offered: a division of the league and a puzzle it lists
            foreach ($view->divisions as $division) {
                $ofDivision = is_array($submitted[$division->id] ?? null) ? $submitted[$division->id] : [];

                foreach (array_keys($view->puzzles->puzzles) as $puzzleId) {
                    $value = $ofDivision[$puzzleId] ?? null;

                    if (!is_string($value) || !in_array($value, [self::AUTOMATIC, self::SHOWN, self::NOT_SHOWN], true)) {
                        continue;
                    }

                    $posted[$division->id . '|' . $puzzleId] = $value;
                    $choices[] = new LeagueDivisionPuzzleChoice($division->id, (string) $puzzleId, match ($value) {
                        self::SHOWN => true,
                        self::NOT_SHOWN => false,
                        default => null,
                    });
                }
            }

            $showTopTimes = $request->request->getBoolean('show_top_times');

            try {
                $this->messageBus->dispatch(new SetLeagueDivisionPuzzles($leagueId, $choices, $showTopTimes));
                $this->leagueLiveUpdates->changed($leagueId);
                [$message, $landing] = $this->changed($view, $choices);
                $this->addFlash('success', $message);
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $landing);

                return $this->redirectToRoute('league_puzzles', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused) {
                // The nights changed since the page was read (a puzzle or a division went away): show what is saved, as
                // the message says - not the refused submission
                $error = $this->translator->trans('league_manage.puzzles.refused');
                $showTopTimes = $view->puzzles->showTopTimes;
            }
        }

        $response = $this->render('league_manage/puzzles.html.twig', [
            'league' => $view,
            'posted' => $error === null ? $posted : [],
            'show_top_times' => $showTopTimes,
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * What a save did: one choice in words, landing on its puzzle - several in one sentence
     *
     * @param list<LeagueDivisionPuzzleChoice> $choices
     *
     * @return array{string, string}
     */
    private function changed(LeagueView $view, array $choices): array
    {
        $changed = array_values(array_filter($choices, static fn (LeagueDivisionPuzzleChoice $choice): bool => ($view->puzzles->decisions[$choice->divisionId][$choice->puzzleId]->choice ?? null) !== $choice->shown));

        if (count($changed) !== 1) {
            return [$this->translator->trans('league_manage.puzzles.saved'), ''];
        }

        $divisions = array_column($view->divisions, 'name', 'id');

        return [
            $this->translator->trans('league_manage.puzzles.done.' . match ($changed[0]->shown) {
                true => self::SHOWN,
                false => self::NOT_SHOWN,
                null => self::AUTOMATIC,
            }, [
                '%puzzle%' => $view->puzzles->puzzles[$changed[0]->puzzleId]->name ?? '',
                '%division%' => $divisions[$changed[0]->divisionId] ?? '',
            ]),
            'puzzle-' . $changed[0]->puzzleId,
        ];
    }
}
