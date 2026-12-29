<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\UnknownLeagueRule;
use SpeedPuzzling\Web\FormData\LeagueRulesFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardScoringFormData;
use SpeedPuzzling\Web\FormType\LeagueRulesFormType;
use SpeedPuzzling\Web\FormType\LeagueWizardScoringFormType;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueScoringMode;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The league wizard's "How do results add up?" (creation-wizard.md "A league", J13/J14/J20): the way to score and the
 * missed-night rule from the registered strategies, "Best [N] of [M] nights count" (proposed all but one from 4 nights)
 * and when the others are dropped, the seconds per missing piece. Saved through EditLeague - the rest of the league's
 * rules is kept as it is (the params of a strategy kept while it stays chosen). "Other ways to score" opens the
 * league's settings page with the whole generic rules form.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardScoringController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueRuleFamilies $families,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/body',
            'en' => '/en/league-wizard/{leagueId}/scoring',
            'es' => '/es/league-wizard/{leagueId}/scoring',
            'ja' => '/ja/league-wizard/{leagueId}/scoring',
            'fr' => '/fr/league-wizard/{leagueId}/scoring',
            'de' => '/de/league-wizard/{leagueId}/scoring',
        ],
        name: 'league_wizard_scoring',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);

        if ($state->hasNights() === false) {
            return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId]);
        }

        $rules = $state->rules;
        $countParams = $rules->count->key === BestNCountPolicy::KEY ? $rules->count->params : [];
        $n = $countParams['n'] ?? null;

        $data = new LeagueWizardScoringFormData();
        $data->scoring = $this->families->chosenKey($rules, LeagueRules::SCORING);
        $data->missedWeek = $this->families->chosenKey($rules, LeagueRules::MISSED_WEEK);
        // Proposed while the rules are untouched: all but one night count from 4 nights on - a missed night is the one
        // dropped (J13); once saved, an empty field stays "every night counts"
        $untouched = $rules->scoring->key === LeagueRules::DEFAULT_SCORING
            && $rules->missedWeek->key === LeagueRules::DEFAULT_MISSED_WEEK
            && $rules->penaltySecondsPerPiece === 0;
        $data->bestOf = is_int($n) ? $n : ($untouched && $state->weeksCount >= 4 ? $state->weeksCount - 1 : null);
        $data->dropTiming = is_string($countParams['dropTiming'] ?? null) ? $countParams['dropTiming'] : BestNCountPolicy::AT_END;
        $data->penaltySecondsPerPiece = $rules->penaltySecondsPerPiece;

        // From two divisions; lists of their own are typed on the settings page - here they can only stay
        $divisionPoints = [];

        if (count($state->divisions) >= 2) {
            $data->divisionPoints = LeagueRulesFormData::divisionPoints($rules);
            $divisionPoints = [
                LeagueRulesFormType::SAME_FOR_EVERY_DIVISION,
                ...$data->divisionPoints === LeagueRulesFormType::OWN_PER_DIVISION ? [LeagueRulesFormType::OWN_PER_DIVISION] : [],
                LeagueRulesFormType::WHOLE_ROUND,
            ];
        }

        $form = $this->createForm(LeagueWizardScoringFormType::class, $data, [
            'weeks' => $state->weeksCount,
            'division_points' => $divisionPoints,
            'action' => $this->generateUrl('league_wizard_scoring', ['leagueId' => $state->leagueId, ...ReviewReturn::parameters($request)]),
        ]);
        $form->handleRequest($request);
        $bestN = $rules->count->key === BestNCountPolicy::KEY;

        // "Best N of M": never more nights than the league has (the browser's max is a hint only)
        if ($form->isSubmitted() && $bestN && $data->bestOf !== null && $data->bestOf > $state->weeksCount) {
            $form->get('bestOf')->addError(new FormError($this->translator->trans('league_wizard.scoring.best_of_too_many', ['%weeks%' => $state->weeksCount])));
        }

        if ($form->isSubmitted() && $state->rulesReadable === false) {
            $form->addError(new FormError($this->translator->trans('league_wizard.basics.rules_unreadable')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch(new EditLeague(
                    leagueId: $state->leagueId,
                    name: $state->name,
                    description: $state->description,
                    category: $state->category,
                    rules: self::rules($rules, $data, $bestN),
                ));
                $this->leagueLiveUpdates->changed($state->leagueId);

                return $this->redirectToRoute((ReviewReturn::isAsked($request) ? LeagueWizardStep::Review : LeagueWizardStep::Puzzles)->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused | UnknownLeagueRule | InvalidLeagueRules) {
                $form->addError(new FormError($this->translator->trans('league_wizard.scoring.refused')));
            }
        }

        return $this->page($form, $state);
    }

    /**
     * The league's rules with the answers of this page - a strategy that stays chosen keeps its params
     */
    private static function rules(LeagueRules $rules, LeagueWizardScoringFormData $data, bool $bestN): LeagueRules
    {
        $scoring = (string) $data->scoring;
        $missedWeek = (string) $data->missedWeek;
        $countParams = $rules->count->key === BestNCountPolicy::KEY ? $rules->count->params : [];

        $rules = $rules
            ->withChoice(LeagueRules::SCORING, new LeagueRuleChoice($scoring, $rules->scoring->key === $scoring ? $rules->scoring->params : []))
            ->withChoice(LeagueRules::MISSED_WEEK, new LeagueRuleChoice($missedWeek, $rules->missedWeek->key === $missedWeek ? $rules->missedWeek->params : []));

        // Not asked = nothing changes; "own" stays as it is typed on the settings page
        if ($data->divisionPoints !== null && $data->divisionPoints !== LeagueRulesFormType::OWN_PER_DIVISION) {
            $rules = $rules
                ->withDivisionScoring([])
                ->withPointsFrom($data->divisionPoints === LeagueRulesFormType::WHOLE_ROUND ? LeaguePointsFrom::WholeRound : LeaguePointsFrom::Division);
        }

        // Another way to count the nights, chosen on the settings page, stays as it is (J20)
        if ($bestN) {
            $rules = $rules->withChoice(LeagueRules::COUNT, new LeagueRuleChoice(BestNCountPolicy::KEY, [
                ...$countParams,
                'n' => $data->bestOf,
                'dropTiming' => $data->dropTiming,
            ]));
        }

        return new LeagueRules(
            scoring: $rules->scoring,
            count: $rules->count,
            missedWeek: $rules->missedWeek,
            tieBreaks: $rules->tieBreaks,
            sides: $rules->sides,
            awards: $rules->awards,
            penaltySecondsPerPiece: $data->penaltySecondsPerPiece ?? 0,
            penaliseFinishedMissing: $rules->penaliseFinishedMissing,
            order: $rules->order,
            version: $rules->version,
            divisionsFrom: $rules->divisionsFrom,
            divisionTables: $rules->divisionTables,
            divisionScoring: $rules->divisionScoring,
            overall: $rules->overall,
            seasonWord: $rules->seasonWord,
            sideTables: $rules->sideTables,
            everybody: $rules->everybody,
            pointsFrom: $rules->pointsFrom,
        );
    }

    /**
     * @param FormInterface<LeagueWizardScoringFormData> $form
     */
    private function page(FormInterface $form, LeagueWizardState $state): Response
    {
        return LeagueWizardPages::private($this->render('league_wizard/scoring.html.twig', [
            'form' => $form,
            'state' => $state,
            'step' => LeagueWizardStep::Scoring,
            'scoring_strategies' => $this->families->strategies(LeagueRules::SCORING),
            'missed_week_strategies' => $this->families->strategies(LeagueRules::MISSED_WEEK),
            'place_modes' => array_values(array_map(
                static fn (LeagueScoringMode $mode): string => $mode->key(),
                array_filter($this->families->strategies(LeagueRules::SCORING), static fn (LeagueRule $mode): bool => $mode instanceof LeagueScoringMode && LeagueRuleFamilies::scoresByPlace($mode, $mode->validate([]))),
            )),
            'count_is_best_n' => $state->rules->count->key === BestNCountPolicy::KEY,
        ]));
    }
}
