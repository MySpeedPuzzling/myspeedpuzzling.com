<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\FormData\LeagueRulesFormData;
use SpeedPuzzling\Web\FormData\AddLeagueManagersFormData;
use SpeedPuzzling\Web\FormData\LeagueSettingsFormData;
use SpeedPuzzling\Web\FormType\AddLeagueManagersFormType;
use SpeedPuzzling\Web\FormType\LeagueSettingsFormType;
use SpeedPuzzling\Web\Message\ChangeSeriesLogo;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Query\GetLeagueHomeTeams;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueGroupRepository;
use SpeedPuzzling\Web\Repository\LeaguePuzzleSetItemRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\EventLogos\EventLogoInheritance;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesInWords;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesValidator;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeaguePointsByPlace;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueCountingWeekDays;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's settings (plan v2 ORG `league_settings`): name, address, description, who plays (fixed once it has
 * rounds), its home (MoveLeagueHome) and its rules - the generic rules form (LeagueRulesFormType, J20: every
 * registered strategy with the fields of its paramsSchema()). The stored rules' warnings (`unknown_rule`,
 * `rule_param_dropped`, `rules_newer_version` - LeagueRulesResolver) are shown above the rules. The danger zone deletes
 * the league (#40, ManageLeagueDeleteController). Saved = 303 back here; refused = 422 with the refusal on its field.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageLeagueSettingsController extends AbstractController
{
    public const string RULES_IN_WORDS_HEADER = 'X-League-Rules-In-Words';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWeekRepository $leagueWeekRepository,
        private readonly LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private readonly LeagueGroupRepository $leagueGroupRepository,
        private readonly LeagueDivisionRepository $leagueDivisionRepository,
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly LeagueRuleFamilies $leagueRuleFamilies,
        private readonly LeagueRulesResolver $leagueRulesResolver,
        private readonly LeagueRulesValidator $leagueRulesValidator,
        private readonly LeagueEntrantRepository $leagueEntrantRepository,
        private readonly LeaguePuzzleSetItemRepository $leaguePuzzleSetItemRepository,
        private readonly LeagueRulesInWords $leagueRulesInWords,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly LeagueWords $leagueWords,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly EventLogoInheritance $eventLogoInheritance,
        private readonly GetLeagueHomeTeams $getLeagueHomeTeams,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-ligy/{leagueId}/nastaveni',
            'en' => '/en/manage-league/{leagueId}/settings',
            'es' => '/es/manage-league/{leagueId}/settings',
            'ja' => '/ja/manage-league/{leagueId}/settings',
            'fr' => '/fr/manage-league/{leagueId}/settings',
            'de' => '/de/manage-league/{leagueId}/settings',
        ],
        name: 'league_settings',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $leagueId = strtolower($leagueId);
        $this->denyAccessUnlessGranted(LeagueEditVoter::LEAGUE_MANAGE, $leagueId);

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        assert($playerId !== null);

        // The league's managers set everything of it here but its home and logo (= the series') - they are not the home's team
        $onHomeTeam = $this->isGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId);
        $league = $this->leagueRepository->get($leagueId);
        $storedRules = $league->rules();
        $currentSeriesId = $league->series?->id->toString();
        $currentOrganizationId = $league->organization?->id->toString();
        $currentHome = $currentSeriesId !== null ? LeagueHomeChoice::SERIES . ':' . $currentSeriesId : LeagueHomeChoice::ORGANIZATION . ':' . $currentOrganizationId;
        $nights = $this->leagueWeekRoundRepository->ofLeague($league);
        $categoryLocked = $nights !== [];

        $data = new LeagueSettingsFormData();
        $data->name = $league->name;
        $data->slug = $league->slug;
        $data->description = $league->description;
        $data->category = $league->category;
        $data->home = $currentHome;
        // The divisions, in their order (points per division - moving-divisions.md Part 2)
        $divisionNames = [];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $divisionNames[$division->id->toString()] = $division->name;
        }

        $divisionIds = array_map(strval(...), array_keys($divisionNames));
        $sides = count($this->leagueGroupRepository->ofLeague($league));
        $data->rules = LeagueRulesFormData::fromRules($storedRules, $this->leagueRuleFamilies, $divisionIds, $sides);
        // The league's logo = its series' (docs/features/leagues/README.md "Logo"); a league in an organization has none -
        // its organization's shows. Read before any message clears the entity manager
        $currentLogo = $league->series?->logo;
        $inheritedLogo = $league->series !== null ? $this->eventLogoInheritance->ofSeries($league->series) : $this->eventLogoInheritance->ofOrganization($league->organization);

        $form = $this->createForm(LeagueSettingsFormType::class, $data, [
            'home_field' => $onHomeTeam,
            'logo_field' => $onHomeTeam && $currentSeriesId !== null,
            'remove_logo_field' => $onHomeTeam && $currentSeriesId !== null && $currentLogo !== null && $inheritedLogo !== null,
            'homes' => $onHomeTeam ? $this->getLeagueHomeChoices->forPlayer($playerId, $currentSeriesId, $currentOrganizationId) : [],
            'slug' => true,
            'rules' => true,
            'category_locked' => $categoryLocked,
            'divisions' => $divisionNames,
            'season_word' => $storedRules->seasonWord,
            'sides' => $sides,
            'action' => $this->generateUrl('league_settings', ['leagueId' => $leagueId]),
        ]);
        // A logo chosen for a refused submit comes back (FormPhotoStash) - never for the rules in words, which only read
        $restoredPhotos = $request->headers->has(self::RULES_IN_WORDS_HEADER) ? [] : $this->formPhotoStash->restore($request, $form, $playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);
        $withSides = $sides > 0;
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $countingWeeks = count(array_filter($weeks, static fn (LeagueWeek $week): bool => $week->counts));

        // What the rules chosen now would mean (league_rules_controller.js) - nothing is saved
        if ($form->isSubmitted() && $request->headers->has(self::RULES_IN_WORDS_HEADER)) {
            return $this->inWords($form->get('rules'), $storedRules, $countingWeeks, $league->category, $sides, $divisionNames);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $home = LeagueHomeChoice::parse($data->home);
            assert($home !== null);
            /** @var array<mixed> $rulesData */
            $rulesData = $form->get('rules')->getData();

            $rules = LeagueRulesFormData::toRules($rulesData, $storedRules, $this->leagueRuleFamilies);
            $changed = $this->changed($league, $data, $currentHome, $storedRules, $rules, $divisionIds, $sides);
            $logoChanged = $onHomeTeam && $currentSeriesId !== null && ($data->logo !== null || ($form->has('removeLogo') && $data->removeLogo));

            try {
                $this->messageBus->dispatch(new EditLeague(
                    leagueId: $leagueId,
                    name: $data->name ?? '',
                    description: $data->description,
                    category: $categoryLocked ? $league->category : ($data->category ?? $league->category),
                    rules: $rules,
                    slug: trim((string) $data->slug) !== '' ? trim((string) $data->slug) : null,
                ));

                // On the series it lives in now - before a move of its home below
                if ($logoChanged) {
                    $this->messageBus->dispatch(new ChangeSeriesLogo(seriesId: $currentSeriesId, logo: $data->logo, remove: $data->removeLogo));
                }

                $this->formPhotoStash->forget($restoredPhotos, $playerId);

                if ($onHomeTeam && $data->home !== $currentHome) {
                    $this->messageBus->dispatch(new MoveLeagueHome(
                        leagueId: $leagueId,
                        seriesId: $home[0] === LeagueHomeChoice::SERIES ? $home[1] : null,
                        organizationId: $home[0] === LeagueHomeChoice::ORGANIZATION ? $home[1] : null,
                        actingPlayerId: $playerId,
                    ));
                }

                $this->leagueLiveUpdates->changed($leagueId);
                $this->addFlash('success', $this->translator->trans('league_manage.flash.saved'));

                $landing = $changed ?? ($logoChanged ? 'setting-logo' : null);

                if ($landing !== null) {
                    $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, $landing);
                }

                return $this->redirectToRoute('league_settings', ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueSlugTaken) {
                $form->get('slug')->addError(new FormError($this->translator->trans('league_manage.errors.slug_taken')));
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueCategoryLocked) {
                $form->get('category')->addError(new FormError($this->translator->trans('league_manage.form.category_locked')));
            } catch (InvalidLeagueRules $refused) {
                $this->markRulesError($form->get('rules'), $refused, $rulesData);
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                // EditLeague is committed already - only the move was refused (off that home's team since the form was
                // opened): say the rest is saved, and tell the live page
                $this->leagueLiveUpdates->changed($leagueId);
                $form->get('home')->addError(new FormError($this->translator->trans('league_manage.form.home_move_refused')));
            }
        }

        $response = $this->render('league_manage/settings.html.twig', [
            'league' => $league,
            'form' => $form,
            'home_teams' => $this->getLeagueHomeTeams->ofLeague($leagueId, $playerId),
            'managers_form' => $onHomeTeam ? $this->createForm(AddLeagueManagersFormType::class, new AddLeagueManagersFormData(), ['action' => $this->generateUrl('league_managers_add', ['leagueId' => $leagueId])]) : null,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $playerId),
            'current_logo' => $currentLogo,
            'inherited_logo' => $inheritedLogo,
            'resolved' => $this->leagueRulesResolver->resolve($storedRules, $divisionIds),
            'families' => $this->leagueRuleFamilies,
            'choices' => $this->leagueRulesInWords->choices($storedRules, $countingWeeks),
            'together' => $this->leagueRulesInWords->together($storedRules, $countingWeeks, $league->category, $sides, $divisionNames),
            // The points editor's boxes (moving-divisions.md Part 2) - strategy key => its list and later-places params
            'points_lists' => $this->pointsLists(),
            // Another answer to "Points for each division" counts a running league again (moving-divisions.md Part 7)
            'points_change' => count($divisionIds) >= 2 ? [
                'stored' => LeagueRulesFormData::divisionPoints($storedRules),
                'played' => array_any($nights, fn (LeagueWeekRound $night): bool => $night->round->startsAt <= $this->clock->now()),
            ] : null,
            'unfinished' => $this->leagueRulesInWords->unfinishedPuzzle($storedRules),
            'with_sides' => $withSides,
            'with_everybody' => LeagueRuleFamilies::isOffered(LeagueRules::EVERYBODY, count($divisionIds), $sides),
            // Which weeks "Weeks that count" counts (LeagueCountingWeekDays)
            'counting_week_days' => LeagueCountingWeekDays::of(
                array_map(static fn (LeagueWeek $week): array => ['id' => $week->id->toString(), 'startsOn' => $week->startsOn, 'counts' => $week->counts], $weeks),
                array_map(
                    static fn (LeagueWeekRound $night): array => ['weekId' => $night->week->id->toString(), 'day' => RoundTimezone::toLocal($night->round->startsAt, $night->round->displayTimezone())],
                    array_values(array_filter($nights, static fn (LeagueWeekRound $night): bool => $night->makeUp === false)),
                ),
            ),
            // What deleting the league takes with it
            'weeks_count' => count($weeks),
            'teams_count' => count(array_filter($this->leagueEntrantRepository->ofLeague($league), static fn (LeagueEntrant $entrant): bool => $entrant->isRemoved() === false)),
            'has_puzzle_plan' => $this->leaguePuzzleSetItemRepository->ofLeague($league) !== [],
            'param_labels' => $this->leagueRuleFamilies->paramLabelKeys($storedRules),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * The row of the page whose setting differs - where it lands after the save; null = nothing does. Compared before the
     * save: the league is changed by it.
     */
    /**
     * @param list<string> $divisionIds
     */
    private function changed(League $league, LeagueSettingsFormData $data, string $currentHome, LeagueRules $stored, LeagueRules $rules, array $divisionIds, int $sides): null|string
    {
        // As the form itself would send them back unchanged, every param filled in
        $before = LeagueRulesFormData::toRules(LeagueRulesFormData::fromRules($stored, $this->leagueRuleFamilies, $divisionIds, $sides), $stored, $this->leagueRuleFamilies);

        return match (true) {
            $data->name !== $league->name, $data->slug !== $league->slug => 'setting-name',
            $data->description !== $league->description => 'setting-description',
            $data->category !== $league->category => 'setting-category',
            $data->home !== $currentHome => 'setting-home',
            $rules->scoring != $before->scoring, $rules->divisionScoring != $before->divisionScoring, $rules->pointsFrom !== $before->pointsFrom => 'rule-' . LeagueRules::SCORING,
            $rules->count != $before->count => 'rule-' . LeagueRules::COUNT,
            $rules->missedWeek != $before->missedWeek => 'rule-' . LeagueRules::MISSED_WEEK,
            $rules->sides != $before->sides => 'rule-' . LeagueRules::SIDES,
            $rules->tieBreaks != $before->tieBreaks => 'rule-' . LeagueRules::TIE_BREAKS,
            $rules->awards != $before->awards => 'rule-' . LeagueRules::AWARDS,
            $rules->overall != $before->overall => 'rule-' . LeagueRules::OVERALL,
            $rules->sideTables !== $before->sideTables => 'rule-' . LeagueRules::SIDE_TABLES,
            $rules->everybody != $before->everybody => 'rule-' . LeagueRules::EVERYBODY,
            $rules->seasonWord !== $before->seasonWord => 'rule-' . LeagueRules::SEASON_WORD,
            $rules != $before => 'rule-unfinished',
            default => null,
        };
    }

    /**
     * Every scoring mode - of the weeks and of the table of everybody - that gives points by place, with the names of its list and later-places params.
     *
     * @return array<string, array{list: string, later: string}>
     */
    private function pointsLists(): array
    {
        $lists = [];

        foreach ([...$this->leagueRuleFamilies->strategies(LeagueRules::SCORING), ...$this->leagueRuleFamilies->strategies(LeagueRules::EVERYBODY)] as $strategy) {
            if ($strategy instanceof LeaguePointsByPlace) {
                $lists[$strategy->key()] = ['list' => $strategy->pointsListParam(), 'later' => $strategy->laterPlacesParam()];
            }
        }

        return $lists;
    }

    /**
     * @param FormInterface<mixed> $rulesForm
     * @param array<string, string> $divisionNames
     */
    private function inWords(FormInterface $rulesForm, LeagueRules $stored, int $countingWeeks, RoundCategory $category, int $sides, array $divisionNames): JsonResponse
    {
        $response = new JsonResponse(['lines' => []], Response::HTTP_UNPROCESSABLE_ENTITY);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        if ($rulesForm->isValid() === false) {
            return $response;
        }

        /** @var array<mixed> $rulesData */
        $rulesData = $rulesForm->getData();

        try {
            $rules = $this->leagueRulesValidator->validate(LeagueRulesFormData::toRules($rulesData, $stored, $this->leagueRuleFamilies), array_map(strval(...), array_keys($divisionNames)));
        } catch (InvalidLeagueRules) {
            return $response;
        }

        $lines = array_map(fn (TranslatableMessage $line): string => $this->leagueWords->trans($line, $rules->seasonWord), $this->leagueRulesInWords->together($rules, $countingWeeks, $category, $sides, $divisionNames));

        return $response->setData(['lines' => $lines])->setStatusCode(Response::HTTP_OK);
    }

    /**
     * A refusal of the rules on the field it names, with the param's bounds from its schema.
     *
     * @param FormInterface<mixed> $rulesForm
     * @param array<mixed> $rulesData
     */
    private function markRulesError(FormInterface $rulesForm, InvalidLeagueRules $refused, array $rulesData): void
    {
        $path = LeagueRulesFormData::fieldPath($refused->field, $rulesData, $this->leagueRuleFamilies);
        $param = LeagueRulesFormData::param($refused->field, $rulesData, $this->leagueRuleFamilies);
        $field = $rulesForm;

        foreach ($path ?? [] as $name) {
            if ($field->has($name) === false) {
                break;
            }

            $field = $field->get($name);
        }

        $message = match (true) {
            $refused->field === 'v' => $this->translator->trans('league_manage.rules.errors.newer_version'),
            $param === null => $this->translator->trans('league_manage.rules.errors.invalid'),
            $param->type === LeagueRuleParam::INT_LIST => $this->translator->trans('league_manage.rules.errors.int_list', ['%min%' => $param->min, '%max%' => $param->max, '%items%' => $param->maxItems]),
            $param->type === LeagueRuleParam::CHOICE, $param->type === LeagueRuleParam::BOOL => $this->translator->trans('league_manage.rules.errors.invalid'),
            $param->type === LeagueRuleParam::TEXT => $this->translator->trans('league_manage.rules.errors.text', ['%max%' => $param->max]),
            $param->nullable => $this->translator->trans('league_manage.rules.errors.int_or_empty', ['%min%' => $param->min, '%max%' => $param->max]),
            default => $this->translator->trans('league_manage.rules.errors.int', ['%min%' => $param->min, '%max%' => $param->max]),
        };

        $field->addError(new FormError($message));
    }
}
