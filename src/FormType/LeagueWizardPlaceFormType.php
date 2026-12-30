<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\LeagueWizardPlaceFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardWeekdays;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\TypedClockTime;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One place row of the league wizard's "Where and when do you play?" - the weekday names in the page's language (ICU).
 *
 * @extends AbstractType<LeagueWizardPlaceFormData>
 */
final class LeagueWizardPlaceFormType extends AbstractType
{
    /**
     * The date picker's time field (`.claude/rules/frontend.md` "one picker") that also takes a typed time
     */
    public const string START_TIME_OPTIONS = '{"noCalendar": true, "enableTime": true, "time_24hr": true, "dateFormat": "H:i", "allowInput": true}';

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'league_wizard.places.place_name',
            'field_mark' => FieldMark::Needed,
            'required' => false,
            'attr' => ['maxlength' => LeagueWizardPlaceFormData::NAME_MAX_LENGTH, 'placeholder' => 'league_wizard.places.place_name_placeholder'],
        ]);

        $builder->add('weekday', ChoiceType::class, [
            'label' => 'league_wizard.places.weekday',
            'field_mark' => FieldMark::Needed,
            'required' => false,
            // "The day changes" appended after the weekdays - the guide's words and order stay as they are
            'choices' => [
                ...array_flip(LeagueWizardWeekdays::names($this->translator->getLocale())),
                $this->translator->trans('league_wizard.places.weekday_changes') => LeagueWizardPlaceFormData::DAY_CHANGES,
            ],
            'choice_translation_domain' => false,
            'placeholder' => 'league_wizard.places.weekday_placeholder',
        ]);

        $builder->add('startTime', TextType::class, [
            'label' => 'league_wizard.places.start_time',
            'field_mark' => FieldMark::Needed,
            'required' => false,
            'attr' => ['class' => 'date-picker', 'autocomplete' => 'off', 'placeholder' => '18:30', 'data-datepicker-options' => self::START_TIME_OPTIONS],
        ]);
        // "1800", "6 pm"… = HH:MM, shown back so; what cannot be read stays as typed and is asked again
        $builder->get('startTime')->addViewTransformer(new CallbackTransformer(
            static fn (null|string $time): null|string => $time,
            static fn (null|string $typed): null|string => TypedClockTime::normalize($typed) ?? $typed,
        ));

        // Every IANA zone, the country's own first (preferred) - a country with one zone needs no answer
        $builder->add('timezone', ChoiceType::class, [
            'label' => 'league_wizard.places.timezone',
            'field_mark' => FieldMark::Needed,
            'required' => false,
            'choices' => LeagueWizardTimezones::choices(),
            'preferred_choices' => LeagueWizardTimezones::ofCountry(is_string($options['country']) ? $options['country'] : null),
            'choice_translation_domain' => false,
            'placeholder' => 'league_wizard.places.timezone_placeholder',
        ]);
        // The day of each week of a place whose day changes - rendered in the season strip (_season.html.twig)
        $builder->add('days', CollectionType::class, [
            'entry_type' => TextType::class,
            'allow_add' => true,
            'allow_delete' => true,
            'required' => false,
            'label' => false,
            'error_bubbling' => false,
        ]);
        $builder->add('side', TextType::class, [
            'label' => 'league_wizard.places.side',
            'field_mark' => FieldMark::Needed,
            'help' => 'league_wizard.places.side_help',
            'required' => false,
            'attr' => ['maxlength' => 60, 'autocomplete' => 'off', 'placeholder' => 'league_wizard.places.side_placeholder'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LeagueWizardPlaceFormData::class,
            'label' => false,
            'country' => null,
        ]);
        $resolver->setAllowedTypes('country', ['null', 'string']);
    }
}
