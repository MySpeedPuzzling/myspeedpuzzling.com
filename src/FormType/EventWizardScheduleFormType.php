<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EventWizardScheduleFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The Structure step's schedule table (W-creation-wizard-research.md §3.5): every round's name, start, who competes and
 * time limit editable, "remove" per round, spare rows for new rounds. One row per key of the data's `rows` (a round id,
 * or `new<N>`) - built from the data handed to the form, never from what is posted. An event in a country with several
 * clocks (option `country`) is also asked the starts' time zone (`timezone`), as Basics is.
 *
 * @extends AbstractType<EventWizardScheduleFormData>
 */
final class EventWizardScheduleFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $rows = $builder->create('rows', FormType::class, ['label' => false]);

        /** @var array<string, bool> $rowKeys key => existing round */
        $rowKeys = $options['row_keys'];

        foreach ($rowKeys as $key => $existing) {
            $rows->add($key, EventWizardScheduleRowFormType::class, [
                'label' => false,
                'existing' => $existing,
            ]);
        }

        $builder->add($rows);

        // The zone the starts are typed in - asked only for an event in a country with several clocks (US, Canada,
        // Australia…), its zones first: Basics' list and labels (LeagueWizardTimezones). Set and read by the controller
        $country = is_string($options['country']) ? $options['country'] : null;

        if (LeagueWizardTimezones::hasSeveralClocks($country)) {
            $builder->add('timezone', ChoiceType::class, [
                'label' => 'event_wizard.basics.timezone',
                'help' => 'event_wizard.basics.timezone_help',
                'mapped' => false,
                'required' => false,
                'placeholder' => false,
                'choices' => LeagueWizardTimezones::choices(),
                'preferred_choices' => LeagueWizardTimezones::ofCountry($country),
                'choice_translation_domain' => false,
            ]);
        }

        // "Finish later": saved like "Save & continue", then the draft's page
        $builder->add('later', SubmitType::class, [
            'label' => 'event_wizard.finish_later',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardScheduleFormData::class,
            // A line that is used is filled in whole: no star and no "optional"
            'field_marks' => false,
            'row_keys' => [],
            // the event's country (lower-case code) - a country with several clocks is asked the zone
            'country' => null,
        ]);
        $resolver->setAllowedTypes('row_keys', 'array');
        $resolver->setAllowedTypes('country', ['null', 'string']);
    }
}
