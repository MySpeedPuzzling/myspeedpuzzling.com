<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\FormData\LeagueWizardPlaceFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardPlacesFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * "Where and when do you play?" (creation-wizard.md "A league", J5/J16): whether places compete (sides), the places
 * (rows added by "+ another place"), country, season with its skipped weeks, time limit, awards night, divisions. Validation: LeagueWizardPlacesFormData.
 *
 * @extends AbstractType<LeagueWizardPlacesFormData>
 */
final class LeagueWizardPlacesFormType extends AbstractType
{
    public function __construct(
        private readonly CountryChoices $countryChoices,
    ) {
    }

    public static function emptyPlace(mixed $country): LeagueWizardPlaceFormData
    {
        $place = new LeagueWizardPlaceFormData();
        $place->timezone = LeagueWizardTimezones::defaultOf(is_string($country) ? $country : null);

        return $place;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('places', CollectionType::class, [
            'entry_type' => LeagueWizardPlaceFormType::class,
            'entry_options' => ['country' => $options['country']],
            'allow_add' => true,
            'allow_delete' => true,
            // The empty rows go, the first one stays to be asked for (LeagueWizardPlacesController::withoutEmptyPlaces())
            'delete_empty' => static fn (null|LeagueWizardPlaceFormData $place): bool => $place === null,
            // A place added later starts in the country's zone too
            'prototype_data' => self::emptyPlace($options['country']),
            'label' => false,
            'error_bubbling' => false,
        ]);

        $builder->add('country', ChoiceType::class, [
            'label' => 'league_wizard.places.country',
            'help' => 'league_wizard.places.country_help',
            'choices' => $this->countryChoices->choices(),
            'placeholder' => 'competition.form.country_placeholder',
            'autocomplete' => true,
            'choice_translation_domain' => false,
            'choice_attr' => CountryChoices::choiceAttr(...),
            'tom_select_options' => CountryChoices::TOM_SELECT_OPTIONS,
        ]);

        $builder->add('firstNight', DateType::class, [
            'label' => 'league_wizard.places.first_night',
            'help' => 'league_wizard.places.first_night_help',
            'widget' => 'single_text',
            'input' => 'datetime_immutable',
            // A text field the date picker takes over (datepicker_controller.js: our calendar with a mouse, the
            // device's own picker on a phone); the posted value stays yyyy-MM-dd
            'html5' => false,
            'format' => 'yyyy-MM-dd',
            'attr' => [
                'class' => 'date-picker',
                'autocomplete' => 'off',
                'data-datepicker-options' => '{"dateFormat": "Y-m-d", "altInput": true}',
            ],
        ]);

        $builder->add('weeks', IntegerType::class, [
            'label' => 'league_wizard.places.weeks',
            'attr' => ['min' => 1, 'max' => League::MAX_WEEKS, 'inputmode' => 'numeric'],
        ]);

        // The weeks without puzzling, any day of each - the week strip's checkboxes (league_wizard/_season.html.twig)
        $builder->add('skippedWeeks', CollectionType::class, [
            'entry_type' => TextType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => true,
            'label' => false,
        ]);

        $builder->add('minutesLimit', IntegerType::class, [
            'label' => 'league_wizard.places.minutes_limit',
            'help' => 'league_wizard.places.minutes_limit_help',
            'attr' => ['min' => 1, 'max' => 1440, 'inputmode' => 'numeric', 'placeholder' => '90'],
        ]);

        $builder->add('awardsNight', CheckboxType::class, [
            'label' => 'league_wizard.places.awards_night',
            'help' => 'league_wizard.places.awards_night_help',
            'required' => false,
        ]);

        $builder->add('awardsDate', DateType::class, [
            'label' => 'league_wizard.places.awards_date',
            'help' => 'league_wizard.places.awards_date_help',
            'required' => false,
            'widget' => 'single_text',
            'input' => 'datetime_immutable',
            'html5' => false,
            'format' => 'yyyy-MM-dd',
            'attr' => [
                'class' => 'date-picker',
                'autocomplete' => 'off',
                'data-datepicker-options' => '{"dateFormat": "Y-m-d", "altInput": true}',
            ],
        ]);

        $builder->add('hasDivisions', ChoiceType::class, [
            'label' => 'league_wizard.places.has_divisions',
            'help' => 'league_wizard.places.has_divisions_help',
            'expanded' => true,
            'choices' => [
                'league_wizard.places.has_divisions_no' => false,
                'league_wizard.places.has_divisions_yes' => true,
            ],
            'empty_data' => '0',
        ]);

        $builder->add('divisions', CollectionType::class, [
            'entry_type' => TextType::class,
            'entry_options' => [
                'label' => false,
                'required' => false,
                'attr' => ['maxlength' => 60],
            ],
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => true,
            'label' => 'league_wizard.places.divisions',
            'error_bubbling' => false,
        ]);

        $builder->add('sides', ChoiceType::class, [
            'label' => 'league_wizard.places.sides',
            'expanded' => true,
            'choices' => [
                'league_wizard.places.sides_no' => false,
                'league_wizard.places.sides_yes' => true,
            ],
            'empty_data' => '0',
        ]);

        $builder->add('placesRankedApart', CheckboxType::class, [
            'label' => 'league_wizard.places.ranked_apart',
            'help' => 'league_wizard.places.ranked_apart_help',
            'required' => false,
        ]);

        $builder->add('groupsShareRound', CheckboxType::class, [
            'label' => 'league_wizard.places.share_round',
            'help' => 'league_wizard.places.share_round_help',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardPlacesFormData::class,
            'country' => null,
        ]);
        $resolver->setAllowedTypes('country', ['null', 'string']);
    }
}
