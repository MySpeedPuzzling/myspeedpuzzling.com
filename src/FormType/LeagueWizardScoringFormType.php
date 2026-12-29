<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\LeagueWizardScoringFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * "How do results add up?" (creation-wizard.md "A league", J20): the ways to score and the missed-night rules are the
 * registered strategies (LeagueRuleFamilies - a new strategy class shows up here with no change), the default first,
 * each labelled by its own name translation; its help is shown under it by the template. Everything else of the rules
 * (params, ties, award lines) is on the league's settings page ("Other ways to score").
 *
 * @extends AbstractType<LeagueWizardScoringFormData>
 */
final class LeagueWizardScoringFormType extends AbstractType
{
    public function __construct(
        private readonly LeagueRuleFamilies $families,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var int $weeks */
        $weeks = $options['weeks'];

        $builder->add('scoring', ChoiceType::class, [
            'label' => 'league_wizard.scoring.scoring',
            'expanded' => true,
            'choices' => $this->choices(LeagueRules::SCORING, LeagueRules::DEFAULT_SCORING),
        ]);

        /** @var list<string> $divisionPoints */
        $divisionPoints = $options['division_points'];

        if ($divisionPoints !== []) {
            $builder->add('divisionPoints', ChoiceType::class, [
                'label' => 'league_wizard.scoring.division_points.label',
                'expanded' => true,
                'choices' => array_combine(array_map(static fn (string $answer): string => 'league_wizard.scoring.division_points.' . $answer, $divisionPoints), $divisionPoints),
            ]);
        }

        $builder->add('bestOf', IntegerType::class, [
            'label' => 'league_wizard.scoring.best_of',
            'label_translation_parameters' => ['%weeks%' => $weeks],
            'help' => 'league_wizard.scoring.best_of_help',
            'required' => false,
            'attr' => ['min' => 1, 'max' => max(1, $weeks), 'inputmode' => 'numeric'],
        ]);

        $builder->add('dropTiming', ChoiceType::class, [
            'label' => 'league_wizard.scoring.drop_timing',
            'expanded' => true,
            'choices' => [
                'league_wizard.scoring.drop_at_end' => BestNCountPolicy::AT_END,
                'league_wizard.scoring.drop_every_week' => BestNCountPolicy::EVERY_WEEK,
            ],
        ]);

        $builder->add('missedWeek', ChoiceType::class, [
            'label' => 'league_wizard.scoring.missed_week',
            'expanded' => true,
            'choices' => $this->choices(LeagueRules::MISSED_WEEK, LeagueRules::DEFAULT_MISSED_WEEK),
        ]);

        $builder->add('penaltySecondsPerPiece', IntegerType::class, [
            'label' => 'league_wizard.scoring.penalty',
            'help' => 'league_wizard.scoring.penalty_help',
            'attr' => ['min' => 0, 'max' => 600, 'inputmode' => 'numeric'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardScoringFormData::class,
            'weeks' => 0,
            // The answers to "Points for each division" - none for a league without divisions to choose between
            'division_points' => [],
        ]);
        $resolver->setAllowedTypes('weeks', 'int');
        $resolver->setAllowedTypes('division_points', 'array');
    }

    /**
     * @return array<string, string> name translation key => strategy key, the family's default first
     */
    private function choices(string $family, string $default): array
    {
        $strategies = $this->families->strategies($family);
        usort($strategies, static fn (LeagueRule $a, LeagueRule $b): int => ($b->key() === $default) <=> ($a->key() === $default));
        $choices = [];

        foreach ($strategies as $strategy) {
            $choices[$strategy->nameKey()] = $strategy->key();
        }

        return $choices;
    }
}
