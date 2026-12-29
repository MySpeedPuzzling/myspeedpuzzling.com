<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OfficialResultsProtected;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\PuzzleAlreadyInCompetitionRound;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNameAlreadyPublic;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleFormatRefused;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\FormData\EventWizardPuzzleSlotFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardPuzzleGroupFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardPuzzlesFormData;
use SpeedPuzzling\Web\FormType\LeagueWizardPuzzlesFormType;
use SpeedPuzzling\Web\FormType\RoundPuzzleFormType;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPuzzles;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardNightState;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardPuzzleGroup;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\EventWizard\WizardAnswers;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleKeptMessage;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\League\LeagueWizardRoundPuzzles;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The league wizard's "Which puzzle each night?" (creation-wizard.md "A league", J15) - per division: later, a puzzle
 * for each week (every place plays it that week) or a pool the teams rotate through (every night of the division holds
 * the pool as a "pick 1" round - each team's chosen puzzle is recorded with its result). Only what is filled is set, as
 * whole lists (SetUpLeagueWizardPuzzles), so sending the page again changes nothing. A pool is joined, never replaced:
 * every puzzle its nights hold stays unless the page listed it and it was unticked, and a puzzle secret on its night
 * stays there. Nights that differ (one changed on its own page) are said to and stay as they are unless chosen again.
 * Regular nights only - a make-up night gets its puzzle on its own page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardPuzzlesController extends AbstractController
{
    /**
     * What the nights' own pages refuse too (results entered, a stopwatch started, a secret puzzle, a night removed
     * meanwhile) - said above the page, nothing written
     */
    private const array REFUSALS = [
        PuzzleAlreadyInCompetitionRound::class,
        PuzzleNotFound::class,
        PuzzleHiddenByHand::class,
        PuzzleIsStillSecret::class,
        PuzzleNameAlreadyPublic::class,
        AutomaticRevealChangedMeanwhile::class,
        OfficialResultsProtected::class,
        OnlineTimingInUse::class,
        CompetitionRoundNotFound::class,
    ];

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueWizardPages $pages,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly RoundPuzzleFormType $roundPuzzleFormType,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly WizardAnswers $wizardAnswers,
        private readonly SecretPuzzleKeptMessage $secretPuzzleKeptMessage,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * Under which name WizardAnswers keeps how the puzzles of a division (null = the whole league) are chosen
     */
    public static function poolQuestion(null|string $divisionId): string
    {
        return 'puzzles_' . ($divisionId ?? 'all');
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/puzzle',
            'en' => '/en/league-wizard/{leagueId}/puzzles',
            'es' => '/es/league-wizard/{leagueId}/puzzles',
            'ja' => '/ja/league-wizard/{leagueId}/puzzles',
            'fr' => '/fr/league-wizard/{leagueId}/puzzles',
            'de' => '/de/league-wizard/{leagueId}/puzzles',
        ],
        name: 'league_wizard_puzzles',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);

        if ($state->hasNights() === false) {
            return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId]);
        }

        $groups = self::groups($state);
        $data = new LeagueWizardPuzzlesFormData();

        foreach ($groups as $group) {
            $groupData = new LeagueWizardPuzzleGroupFormData();
            $groupData->mode = $this->currentMode($state, $group);
            $groupData->poolShown = array_keys($group->openPuzzles());
            $groupData->poolKept = $groupData->poolShown;
            $groupData->pool = array_map(static fn (): EventWizardPuzzleSlotFormData => new EventWizardPuzzleSlotFormData(), range(1, LeagueWizardPuzzleGroupFormData::POOL_SLOTS));
            $groupData->weekly = array_map(static fn (): EventWizardPuzzleSlotFormData => new EventWizardPuzzleSlotFormData(), $group->weeks);
            // An id per slot, carried by the page: a new puzzle typed here is created once however often it is sent
            $groupData->poolIds = array_map(static fn (): string => Uuid::uuid7()->toString(), $groupData->pool);
            $groupData->weeklyIds = array_map(static fn (): string => Uuid::uuid7()->toString(), $groupData->weekly);
            $data->groups[] = $groupData;
        }

        // Only nights of events someone else manages: nothing to set here
        if ($groups === []) {
            return LeagueWizardPages::private($this->render('league_wizard/puzzles.html.twig', [
                'form' => null,
                'state' => $state,
                'groups' => [],
                'step' => LeagueWizardStep::Puzzles,
                'brand_choices' => [],
            ]));
        }

        $competitionId = $groups[0]->nights[0]->competitionId;
        $form = $this->createForm(LeagueWizardPuzzlesFormType::class, $data, [
            'competition_id' => $competitionId,
            'action' => $this->generateUrl('league_wizard_puzzles', ['leagueId' => $state->leagueId, ...ReviewReturn::parameters($request)]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $this->checkUpFront($form, $data);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $this->getUser();
            assert($user !== null);
            $message = $this->message($state, $groups, $data, $user->getUserIdentifier());

            if ($message->rounds !== []) {
                try {
                    $this->messageBus->dispatch($message);
                    $this->leagueLiveUpdates->changed($state->leagueId);
                } catch (HandlerFailedException | HttpExceptionInterface $failure) {
                    $format = EventWizardRefusal::find($failure, RoundPuzzleFormatRefused::class);
                    $keptBy = EventWizardRefusal::find($failure, PuzzleIsStillSecret::class)?->keptBy;

                    if ($format !== null) {
                        $form->addError(new FormError($this->translator->trans($format->translationKey(), $format->translationParameters())));
                    } elseif (EventWizardRefusal::find($failure, SecretPuzzlesWouldBeRevealed::class) !== null) {
                        $form->addError(new FormError($this->translator->trans('league_wizard.puzzles.refused_secret')));
                    } elseif ($keptBy !== null) {
                        $form->addError(new FormError($this->secretPuzzleKeptMessage->forViewer($keptBy, $this->retrieveLoggedUserProfile->getProfile()?->playerId)));
                    } elseif (self::isRefusal($failure)) {
                        $form->addError(new FormError($this->translator->trans('league_wizard.puzzles.refused')));
                    } else {
                        throw $failure;
                    }

                    return $this->page($form, $state, $groups, $competitionId);
                }
            }

            foreach ($data->groups as $index => $groupData) {
                if (isset($groups[$index])) {
                    $this->wizardAnswers->remember($state->leagueId, self::poolQuestion($groups[$index]->divisionId), (string) $groupData->mode);
                }
            }

            $next = match (true) {
                ReviewReturn::isAsked($request) => LeagueWizardStep::Review->route(),
                ReviewReturn::isDoneAsked($request) => 'league_wizard_done',
                default => LeagueWizardStep::Teams->route(),
            };

            return $this->redirectToRoute($next, ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
        }

        return $this->page($form, $state, $groups, $competitionId);
    }

    /**
     * A puzzle twice in one pool, or somebody else's secret puzzle - row errors before anything is written
     *
     * @param FormInterface<LeagueWizardPuzzlesFormData> $form
     */
    private function checkUpFront(FormInterface $form, LeagueWizardPuzzlesFormData $data): void
    {
        foreach ($data->groups as $groupIndex => $group) {
            $seen = [];

            foreach (['pool' => $group->pool, 'weekly' => $group->weekly] as $list => $slots) {
                foreach ($slots as $slotIndex => $slot) {
                    $puzzleId = $slot->catalogueId();

                    if ($puzzleId === null) {
                        continue;
                    }

                    $field = $form->get('groups')->get((string) $groupIndex)->get($list)->get((string) $slotIndex)->get('puzzle');

                    try {
                        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);
                    } catch (PuzzleNotFound) {
                        $field->addError(new FormError($this->translator->trans('league_wizard.puzzles.not_available')));
                    }

                    if ($list === 'pool' && isset($seen[$puzzleId])) {
                        $field->addError(new FormError($this->translator->trans('league_wizard.puzzles.twice_in_pool')));
                    }

                    $seen[$puzzleId] = true;
                }
            }
        }
    }

    /**
     * @param list<LeagueWizardPuzzleGroup> $groups
     */
    private function message(LeagueWizardState $state, array $groups, LeagueWizardPuzzlesFormData $data, string $userId): SetUpLeagueWizardPuzzles
    {
        $newPuzzles = [];
        $rounds = [];

        foreach ($data->groups as $groupIndex => $groupData) {
            $group = $groups[$groupIndex] ?? null;

            if ($group === null || in_array($groupData->mode, [LeagueWizardPuzzleGroupFormData::LATER, LeagueWizardPuzzleGroupFormData::KEEP], true)) {
                continue;
            }

            if ($groupData->mode === LeagueWizardPuzzleGroupFormData::POOL) {
                $slots = [];

                foreach ($groupData->pool as $index => $slot) {
                    if ($slot->hasPuzzle()) {
                        $slots[] = [$slot, $groupData->poolIds[$index] ?? null];
                    }
                }

                $inPool = array_keys($group->openPuzzles());
                $takenOut = array_intersect($groupData->poolTakenOut(), $inPool);

                // Nothing picked, nothing unticked: the pool stays exactly as it is
                if ($slots === [] && $takenOut === [] && ($group->hasPuzzles() === false || $group->isPool($this->poolChosen($state, $group)))) {
                    continue;
                }

                [$pickedIds, $newKeys] = $this->slots($slots, 'g' . $groupIndex . '-pool', $group, $group->nights[0]->roundId, $userId, $newPuzzles);

                foreach ($group->nights as $night) {
                    // What any night holds is in the pool and the ones picked join it; a night keeps its own secret ones
                    $puzzleIds = array_values(array_unique([...array_diff([...$inPool, ...$night->puzzleIds], $takenOut), ...$pickedIds]));
                    $rounds[] = self::roundPuzzles($state, $night, $puzzleIds, $newKeys, count($puzzleIds) + count($newKeys) > 1);
                }

                continue;
            }

            foreach ($group->weeks as $weekIndex => $week) {
                $slot = $groupData->weekly[$weekIndex] ?? null;

                if ($slot === null || $slot->hasPuzzle() === false) {
                    continue;
                }

                $nights = $group->ofWeek($week);
                [$catalogueIds, $newKeys] = $this->slots([[$slot, $groupData->weeklyIds[$weekIndex] ?? null]], 'g' . $groupIndex . '-w' . $week, $group, $nights[0]->roundId, $userId, $newPuzzles);

                foreach ($nights as $night) {
                    $rounds[] = self::roundPuzzles($state, $night, $catalogueIds, $newKeys, false);
                }
            }
        }

        return new SetUpLeagueWizardPuzzles($state->leagueId, $newPuzzles, $rounds);
    }

    /**
     * The catalogue ids of the slots, and the keys of their new puzzles - each added once, to $firstRoundId, under the id
     * the page carried for its slot (sent again = the same puzzle, SetUpLeagueWizardPuzzlesHandler)
     *
     * @param list<array{EventWizardPuzzleSlotFormData, null|string}> $slots
     * @param array<string, AddPuzzleToCompetitionRound> $newPuzzles
     *
     * @return array{list<string>, list<string>}
     */
    private function slots(array $slots, string $prefix, LeagueWizardPuzzleGroup $group, string $firstRoundId, string $userId, array &$newPuzzles): array
    {
        $catalogueIds = [];
        $newKeys = [];

        foreach ($slots as $index => [$slot, $slotId]) {
            // Typed as new and made by an earlier send of this page: the puzzle it became
            $catalogueId = $slot->catalogueId() ?? ($slotId !== null ? $group->puzzleOfRow($slotId) : null);

            if ($catalogueId !== null) {
                $catalogueIds[] = $catalogueId;

                continue;
            }

            $key = $prefix . '-' . $index;
            $newPuzzles[$key] = new AddPuzzleToCompetitionRound(
                roundPuzzleId: $slotId !== null && Uuid::isValid($slotId) ? Uuid::fromString($slotId) : Uuid::uuid7(),
                roundId: $firstRoundId,
                userId: $userId,
                brand: trim((string) $slot->brand),
                puzzle: trim((string) $slot->puzzle),
                piecesCount: $slot->piecesCount,
                puzzlePhoto: null,
                eans: EanList::fromInputs([]),
                brandCodes: BrandCodeList::fromInputs([]),
                hideUntilRoundStarts: false,
            );
            $newKeys[] = $key;
        }

        return [$catalogueIds, $newKeys];
    }

    /**
     * @param list<string> $catalogueIds
     * @param list<string> $newKeys
     */
    private static function roundPuzzles(LeagueWizardState $state, LeagueWizardNightState $night, array $catalogueIds, array $newKeys, bool $pool): LeagueWizardRoundPuzzles
    {
        $wanted = $pool ? RoundPuzzleFormat::Pick : RoundPuzzleFormat::Total;
        $same = $night->puzzleFormat === $wanted && ($wanted === RoundPuzzleFormat::Total || $night->puzzlesToSolve === 1);

        return new LeagueWizardRoundPuzzles(
            roundId: $night->roundId,
            competitionId: $night->competitionId,
            catalogueIds: $catalogueIds,
            newPuzzleKeys: $newKeys,
            format: $same ? null : new EditCompetitionRound(
                roundId: $night->roundId,
                competitionId: $night->competitionId,
                name: $night->roundName,
                minutesLimit: $night->minutesLimit ?? 0,
                startsAt: $night->startsAt,
                timezone: $night->timezone,
                badgeBackgroundColor: null,
                badgeTextColor: null,
                category: $state->category,
                keepFields: EditCompetitionRound::FIELDS,
                puzzleFormat: $wanted,
                puzzlesToSolve: $pool ? 1 : null,
            ),
        );
    }

    /**
     * A group per division (one without divisions, or when they play in one round): its regular nights and its weeks in
     * order, each round once
     *
     * @return list<LeagueWizardPuzzleGroup>
     */
    private static function groups(LeagueWizardState $state): array
    {
        $shared = $state->groupsShareRounds();
        $divisions = $state->divisions === [] || $shared ? [['id' => null, 'name' => null]] : $state->divisions;
        $groups = [];

        foreach ($divisions as $division) {
            $nights = array_values(array_filter($state->editableNights(), static fn (LeagueWizardNightState $night): bool => $night->makeUp === false && ($shared || $night->divisionId === $division['id'])));

            if ($shared) {
                $nights = array_values(array_combine(array_map(static fn (LeagueWizardNightState $night): string => $night->roundId, $nights), $nights));
            }

            if ($nights === []) {
                continue;
            }

            $weeks = array_values(array_unique(array_map(static fn (LeagueWizardNightState $night): int => $night->week, $nights)));
            sort($weeks);

            $groups[] = new LeagueWizardPuzzleGroup($division['id'], $division['name'], $nights, $weeks);
        }

        return $groups;
    }

    /**
     * What the division's nights hold now: nothing yet, one pool everywhere, a puzzle for each week - or different things,
     * which only their own pages can show
     */
    private function currentMode(LeagueWizardState $state, LeagueWizardPuzzleGroup $group): string
    {
        $poolChosen = $this->poolChosen($state, $group);

        return match (true) {
            // "A pool to pick from" chosen without a puzzle yet: nothing of it can be stored, the answer stays chosen
            $group->hasPuzzles() === false => $poolChosen ? LeagueWizardPuzzleGroupFormData::POOL : LeagueWizardPuzzleGroupFormData::LATER,
            $group->isPool($poolChosen) => LeagueWizardPuzzleGroupFormData::POOL,
            $group->isWeekly() => LeagueWizardPuzzleGroupFormData::WEEKLY,
            default => LeagueWizardPuzzleGroupFormData::KEEP,
        };
    }

    private function poolChosen(LeagueWizardState $state, LeagueWizardPuzzleGroup $group): bool
    {
        return $this->wizardAnswers->of($state->leagueId, self::poolQuestion($group->divisionId)) === LeagueWizardPuzzleGroupFormData::POOL;
    }

    private static function isRefusal(\Throwable $failure): bool
    {
        foreach (self::REFUSALS as $class) {
            if (EventWizardRefusal::find($failure, $class) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param FormInterface<LeagueWizardPuzzlesFormData> $form
     * @param list<LeagueWizardPuzzleGroup> $groups
     */
    private function page(FormInterface $form, LeagueWizardState $state, array $groups, string $competitionId): Response
    {
        return LeagueWizardPages::private($this->render('league_wizard/puzzles.html.twig', [
            'form' => $form,
            'state' => $state,
            'groups' => $groups,
            'step' => LeagueWizardStep::Puzzles,
            // The brands of every picker, handed over once (event_wizard_puzzles_controller.js)
            'brand_choices' => $this->roundPuzzleFormType->brandChoices($competitionId),
        ]));
    }
}
