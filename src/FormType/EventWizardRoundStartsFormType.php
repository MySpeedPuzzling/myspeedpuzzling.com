<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EventWizardRoundStartsFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The Structure step's start times (Jan 2026-11-17: "the rounds should always be scheduled by the organizer"): one row
 * per round the template generates - `rows` option = how many - each with its day and time. Sent, the rounds are
 * written with their starts in one transaction (SetUpEventWizardStructure); nothing before that. An event in a country
 * with several clocks (option `country`) is also asked the starts' time zone (`timezone`), as Basics is.
 *
 * @extends AbstractType<EventWizardRoundStartsFormData>
 */
final class EventWizardRoundStartsFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $rows = $builder->create('rows', FormType::class, ['label' => false]);
        $count = $options['rows'];
        assert(is_int($count));

        for ($index = 0; $index < $count; $index++) {
            $rows->add((string) $index, EventWizardRoundStartFormType::class, ['label' => false]);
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

        $builder->add('create', SubmitType::class, [
            'label' => $options['replace'] === true ? 'event_wizard.structure.replace' : 'event_wizard.structure.create',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardRoundStartsFormData::class,
            // Every cell is filled in - the question above the rows says so once: no star and no "optional"
            'field_marks' => false,
            'rows' => 0,
            // The event has rounds: these replace them
            'replace' => false,
            // the event's country (lower-case code) - a country with several clocks is asked the zone
            'country' => null,
        ]);
        $resolver->setAllowedTypes('rows', 'int');
        $resolver->setAllowedTypes('country', ['null', 'string']);
        $resolver->setAllowedTypes('replace', 'bool');
    }
}
