<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\FormData\EventWizardDateRoundFormData;
use SpeedPuzzling\Web\FormData\EventWizardDatesFormData;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Form\AbstractType;
use SpeedPuzzling\Web\Value\EventWizard\DateRoundRow;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The event creation wizard's "Dates + each date's round" (W3) - "Add several dates" (AddEditionsFormType: the rule or
 * the picked days, starting, count, the name pattern) without what the series already says (event types, who can
 * enter - its editions follow the series), plus each date's round: who competes, the time limit, the start time - or
 * "No rounds - just dates on the calendar". A GET form without a name, like the classic page: the preview is a link.
 * A series in a country with several clocks (option `country`, LeagueWizardTimezones::hasSeveralClocks()) is also asked
 * the start's time zone - its country's zones first, as in the event wizard's Basics.
 *
 * @extends AbstractType<EventWizardDatesFormData>
 */
final class EventWizardDatesFormType extends AbstractType
{
    public const string TIME_PICKER_OPTIONS = '{"noCalendar": true, "enableTime": true, "time_24hr": true, "dateFormat": "H:i"}';

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function getParent(): string
    {
        return AddEditionsFormType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->remove('eventTypes')
            ->remove('eligibility');

        $builder->add('withRounds', ChoiceType::class, [
            'label' => 'event_wizard_series.dates.rounds_label',
            'choices' => [
                'event_wizard_series.dates.with_rounds' => true,
                'event_wizard_series.dates.no_rounds' => false,
            ],
            'choice_value' => static fn (null|bool $choice): string => $choice === null ? '' : ($choice ? '1' : '0'),
            'expanded' => true,
            'placeholder' => false,
        ]);

        $builder->add('category', EnumType::class, [
            'class' => RoundCategory::class,
            'label' => 'event_wizard.puzzle.who_competes',
            'choice_label' => static fn (RoundCategory $category): string => self::categoryLabel($category),
            // A select: one compact row per round, the same as every date's rounds in the list
            'expanded' => false,
            'required' => false,
            'placeholder' => false,
        ]);

        $builder->add('teamSize', IntegerType::class, [
            'label' => 'event_wizard.puzzle.team_size',
            'required' => false,
            'attr' => [
                'min' => CompetitionRound::TEAM_SIZE_MIN,
                'max' => CompetitionRound::TEAM_SIZE_MAX,
                'step' => 1,
                'inputmode' => 'numeric',
                'class' => 'w-auto',
            ],
        ]);

        $builder->add('minutesLimit', IntegerType::class, [
            'label' => 'competition.round.form.minutes_limit',
            'required' => false,
            'attr' => ['min' => 1, 'step' => 1, 'inputmode' => 'numeric', 'class' => 'w-auto'],
        ]);

        $builder->add('startTime', TextType::class, [
            'label' => 'event_wizard.basics.start_time',
            'required' => false,
            // A time picker (datepicker_controller.js: our list with a mouse, the device's own on a phone), "HH:MM" -
            // the same as every round row of the page (event_wizard/_date_round_row.html.twig)
            'attr' => [
                'placeholder' => 'event_wizard_series.dates.start_time_example',
                'autocomplete' => 'off',
                'class' => 'date-picker',
                'data-datepicker-options' => self::TIME_PICKER_OPTIONS,
            ],
        ]);

        $builder->add('moreRounds', CollectionType::class, [
            'label' => false,
            'entry_type' => EventWizardDateRoundFormType::class,
            'entry_options' => ['label' => false],
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => false,
            'required' => false,
        ]);

        if (LeagueWizardTimezones::hasSeveralClocks(is_string($options['country']) ? $options['country'] : null)) {
            $builder->add('timezone', ChoiceType::class, [
                'label' => 'event_wizard.basics.timezone',
                'help' => 'event_wizard.basics.timezone_help',
                'required' => false,
                'placeholder' => false,
                'choices' => LeagueWizardTimezones::choices(),
                'preferred_choices' => LeagueWizardTimezones::ofCountry(is_string($options['country']) ? $options['country'] : null),
                'choice_translation_domain' => false,
            ]);
        }

        // The round's fields are asked only with "Each date has rounds"
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $data = $form->getData();

            if (!$data instanceof EventWizardDatesFormData || $data->hasRounds() === false) {
                return;
            }

            if ($data->startTime === null || trim($data->startTime) === '') {
                $form->get('startTime')->addError(new FormError($this->translator->trans('event_wizard_series.dates.start_time_required')));
            } elseif (EventWizardBasicsFormType::startTime($data->startTime) === null) {
                $form->get('startTime')->addError(new FormError($this->translator->trans('event_wizard.basics.start_time_invalid')));
            }

            if ($data->minutesLimit === null || $data->minutesLimit < 1) {
                $form->get('minutesLimit')->addError(new FormError($this->translator->trans('event_wizard_series.dates.minutes_limit_required')));
            }

            if (
                $data->roundCategory() === RoundCategory::Team
                && $data->teamSize !== null
                && ($data->teamSize < CompetitionRound::TEAM_SIZE_MIN || $data->teamSize > CompetitionRound::TEAM_SIZE_MAX)
            ) {
                $form->get('teamSize')->addError(new FormError($this->translator->trans('event_wizard_series.dates.team_size_range', [
                    '%min%' => CompetitionRound::TEAM_SIZE_MIN,
                    '%max%' => CompetitionRound::TEAM_SIZE_MAX,
                ])));
            }

            // The more rounds: the same rules, the error on the row's field
            if (count($data->moreRounds) > DateRoundRow::MAX_PER_DATE - 1) {
                $form->get('moreRounds')->addError(new FormError($this->translator->trans('event_wizard_series.dates.too_many_rounds', ['%max%' => DateRoundRow::MAX_PER_DATE])));
            }

            foreach ($form->get('moreRounds') as $rowForm) {
                $round = $rowForm->getData();

                if (!$round instanceof EventWizardDateRoundFormData) {
                    continue;
                }

                $row = DateRoundRow::of($round->category ?? RoundCategory::Solo, $round->startTime, $round->minutesLimit, $round->teamSize);

                foreach ($row->invalidFields() as $field) {
                    $rowForm->get($field)->addError(new FormError($this->translator->trans(self::rowErrorKey($field), [
                        '%min%' => CompetitionRound::TEAM_SIZE_MIN,
                        '%max%' => CompetitionRound::TEAM_SIZE_MAX,
                    ])));
                }
            }
        });
    }

    /**
     * Who competes as the wizard names it (Solo / Pairs / Teams)
     */
    public static function categoryLabel(RoundCategory $category): string
    {
        return match ($category) {
            RoundCategory::Solo => 'competition.round.category.solo',
            RoundCategory::Duo => 'event_wizard.puzzle.category_pairs',
            RoundCategory::Team => 'event_wizard.puzzle.category_teams',
        };
    }

    /**
     * The message of a round row's wrong field (DateRoundRow::FIELD_*)
     */
    public static function rowErrorKey(string $field): string
    {
        return match ($field) {
            DateRoundRow::FIELD_START_TIME => 'event_wizard_series.dates.start_time_required',
            DateRoundRow::FIELD_MINUTES_LIMIT => 'event_wizard_series.dates.minutes_limit_required',
            DateRoundRow::FIELD_TEAM_SIZE => 'event_wizard_series.dates.team_size_range',
            default => 'event_wizard_series.dates.category_required',
        };
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EventWizardDatesFormData::class,
            // Every answer is needed and stands there already: no star. The one that does not, a round's start, gets its
            // own (event_wizard/_date_round_row.html.twig)
            'field_marks' => false,
            // the series' country (lower-case code) - see the class comment
            'country' => null,
            // `kept` beside the rule: what was changed by hand on the list (EventWizardSeriesDatesController)
            'allow_extra_fields' => true,
        ]);
        $resolver->setAllowedTypes('country', ['null', 'string']);
    }
}
