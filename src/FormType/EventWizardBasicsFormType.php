<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\FieldMark;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ChoiceList\ChoiceListInterface;
use Symfony\Component\Form\ChoiceList\View\ChoiceGroupView;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The event creation wizard's "Basics" (W-creation-wizard-research.md §3.3) - the event form (CompetitionFormType, the
 * same fields, labels and validation) without what belongs elsewhere: the registration and results links (Extras, W6)
 * and "Recurring" (the entry question). New here, for the one round the wizard creates with the event:
 *
 * - `startTime` ("HH:MM", the round's start on the first day, in the zone of the event's country);
 *   (option `start_time` false: left out - several rounds, whose starts are typed per round on Structure, W5);
 * - `timezone` (with the start time): the zone the start is typed in - asked only when the event's country keeps more
 *   than one clock (LeagueWizardTimezones::hasSeveralClocks(): US, Canada, Australia, Mexico, Brazil…), its zones first
 *   (option `country`, the country the page is built for). A country changed on the page to one with several clocks
 *   whose zone was not answered for it (a zone of the country before, or none) gets its default preselected and the
 *   question asked back (422) - never guessed silently. For a one-clock country the field is ignored;
 * - `multiDay` ("It lasts more days") - unticked, the event ends the day it starts (dateTo = dateFrom).
 *
 * The date is required for an online event too: its round needs a start.
 *
 * Option `calendar` (the calendar path, "Something else" - no rounds): "What kind of event" is required and never offers
 * "Competition" (a competition takes one of the other answers - the kind is what tells its draft from a several-rounds
 * draft without rounds, EventWizardPath::of()); an online one may stay undated (ongoing - as the event form allows).
 *
 * @extends AbstractType<CompetitionFormData>
 */
final class EventWizardBasicsFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function getParent(): string
    {
        return CompetitionFormType::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->remove('registrationLink')
            ->remove('resultsLink')
            ->remove('isRecurring');

        if ($options['start_time'] === true) {
            $builder->add('startTime', TextType::class, [
                'label' => 'event_wizard.basics.start_time',
                'mapped' => false,
                'required' => true,
                'constraints' => [new NotBlank(message: 'organizer_form.start_time_required')],
                // A time picker (datepicker_controller.js: our list with a mouse, the device's own on a phone), "HH:MM"
                'attr' => [
                    'placeholder' => 'event_wizard.basics.start_time_example',
                    'autocomplete' => 'off',
                    'class' => 'date-picker',
                    'data-datepicker-options' => '{"noCalendar": true, "enableTime": true, "time_24hr": true, "dateFormat": "H:i"}',
                ],
            ]);

            // Every IANA zone, the country's own first - the league wizard's list and labels (LeagueWizardTimezones)
            $builder->add('timezone', ChoiceType::class, [
                'label' => 'event_wizard.basics.timezone',
                'help' => 'event_wizard.basics.timezone_help',
                'mapped' => false,
                'required' => false,
                'placeholder' => false,
                'choices' => LeagueWizardTimezones::choices(),
                'preferred_choices' => LeagueWizardTimezones::ofCountry(is_string($options['country']) ? $options['country'] : null),
                'choice_translation_domain' => false,
            ]);
        }

        if ($options['calendar'] === true) {
            $builder->add('eventTypes', EventTypesType::class, [
                'choices' => array_values(array_filter(EventType::cases(), static fn (EventType $type): bool => $type !== EventType::Competition)),
                'help' => 'event_wizard.calendar.types_help',
                'field_mark' => FieldMark::Needed,
            ]);
        }

        $builder->add('multiDay', CheckboxType::class, [
            'label' => 'event_wizard.basics.multi_day',
            'mapped' => false,
            'required' => false,
        ]);

        /** @var list<ManagedSeries> $seriesChoices */
        $seriesChoices = $options['series_choices'];

        // "Part of one of your series?" - applied when the event is published or kept as a draft (WizardAnswers)
        if ($seriesChoices !== []) {
            $names = [];

            foreach ($seriesChoices as $series) {
                $names[$series->id] = $series->name . match (true) {
                    $series->isDraft => ' (' . $this->translator->trans('restructure.draft_mark') . ')',
                    $series->isApproved === false => ' (' . $this->translator->trans('restructure.pending_mark') . ')',
                    default => '',
                };
            }

            $builder->add('partOfSeries', ChoiceType::class, [
                'label' => 'event_wizard.review.series',
                'help' => 'event_wizard.review.series_help',
                'mapped' => false,
                'required' => false,
                'placeholder' => 'event_wizard.review.series_none',
                'field_mark' => FieldMark::None,
                'choices' => array_keys($names),
                'choice_label' => static fn (string $id): string => $names[$id] ?? $id,
                'choice_translation_domain' => false,
            ]);
        }

        // A new event's id, made when the page is shown: a second submit of the same page (a double click, a resend)
        // finds the draft the first one created instead of creating another. Anything but a uuid is replaced by a fresh
        // id (EventWizardBasicsController)
        $builder->add('draftId', HiddenType::class, [
            'mapped' => false,
        ]);

        // "Finish later": saved like "Save & continue", then the draft's page
        $builder->add('later', SubmitType::class, [
            'label' => 'event_wizard.finish_later',
        ]);

        // Set by PRE_SUBMIT of this form only: the zone was not answered for the country chosen
        $zoneToCheck = false;

        // One day unless "It lasts more days" is ticked - an end date left in the hidden field is dropped
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use (&$zoneToCheck): void {
            $submitted = $event->getData();

            if (is_array($submitted) === false) {
                return;
            }

            // A page opened before the question was asked here: what the event has stays
            if ($event->getForm()->has('organizationId') && array_key_exists('organizationId', $submitted) === false) {
                $submitted['organizationId'] = $event->getForm()->get('organizationId')->getData();
            }

            if (($submitted['multiDay'] ?? '') === '') {
                $submitted['dateTo'] = $submitted['dateFrom'] ?? null;
            }

            // A country with several clocks and no zone of its own answered (the country changed on the page): its
            // default preselected, the question asked back
            $form = $event->getForm();
            $country = self::sentCountry($form->get('locationCountryCode'), $submitted['locationCountryCode'] ?? null);

            if ($form->has('timezone') && LeagueWizardTimezones::hasSeveralClocks($country)) {
                $zone = $submitted['timezone'] ?? null;

                if (is_string($zone) === false || in_array($zone, LeagueWizardTimezones::ofCountry($country), true) === false) {
                    $submitted['timezone'] = LeagueWizardTimezones::defaultOf($country);
                    $zoneToCheck = true;
                }
            }

            $event->setData($submitted);
        });

        // The round needs its day - for an online event too; an online event on the calendar path may be ongoing (no day)
        $calendar = $options['calendar'] === true;
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($calendar, &$zoneToCheck): void {
            $form = $event->getForm();

            if ($zoneToCheck) {
                $form->get('timezone')->addError(new FormError($this->translator->trans('event_wizard.basics.timezone_check')));
            }
            $undatedAllowed = $calendar && $form->get('isOnline')->getData() === true;

            if ($calendar && $form->get('eventTypes')->getData() === []) {
                $form->get('eventTypes')->addError(new FormError($this->translator->trans('event_wizard.calendar.types_required')));
            }

            if ($undatedAllowed === false && $form->get('dateFrom')->getData() === null && $form->get('dateFrom')->getErrors()->count() === 0) {
                $form->get('dateFrom')->addError(new FormError($this->translator->trans('event_wizard.basics.date_required')));
            }

            $startTime = $form->has('startTime') ? $form->get('startTime')->getData() : null;

            if (is_string($startTime) && $startTime !== '' && self::startTime($startTime) === null) {
                $form->get('startTime')->addError(new FormError($this->translator->trans('event_wizard.basics.start_time_invalid')));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // false: no start time - several rounds have their starts typed per round on the Structure step (W5)
        // true: the calendar path ("Something else") - see the class comment
        // country: the lower-case code the page is built for - its zones come first in the time zone list
        // series_choices: the organiser's series "Part of one of your series?" offers (none: not asked)
        $resolver->setDefaults(['start_time' => true, 'calendar' => false, 'country' => null, 'series_choices' => []]);
        $resolver->setAllowedTypes('series_choices', 'array');
        $resolver->setAllowedTypes('start_time', 'bool');
        $resolver->setAllowedTypes('country', ['null', 'string']);
        $resolver->setAllowedTypes('calendar', 'bool');
    }

    /**
     * The country field's values are not the codes (its choices are grouped, a country twice): the values of the
     * countries with several clocks, for the page to show the time zone question while one of them is chosen
     * (`form.vars.several_clock_values`, organizer-form's data-show-values)
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // The event form's fields say `required: false`: what they need depends on the other answers. Its own pages show no
        // marks (docs/design-system/forms.md)
        foreach (['location', 'dateFrom', 'dateTo'] as $needed) {
            $view[$needed]->vars['field_mark'] = FieldMark::Needed->value;
            $view[$needed]->vars['attr'] = ['aria-required' => 'true'] + (array) $view[$needed]->vars['attr'];
        }

        // Starts with "None"
        if (isset($view['organizationId'])) {
            $view['organizationId']->vars['field_mark'] = FieldMark::None->value;
        }

        $values = [];
        $zones = [];
        $collect = static function (array $choices) use (&$collect, &$values, &$zones): void {
            foreach ($choices as $choice) {
                if ($choice instanceof ChoiceGroupView) {
                    $collect($choice->choices);
                } elseif ($choice instanceof ChoiceView && is_string($choice->data)) {
                    $severalClocks = LeagueWizardTimezones::hasSeveralClocks($choice->data);

                    if ($severalClocks) {
                        $values[] = $choice->value;
                    }

                    // The zone a start is saved in (EventWizardBasicsController::startZone()): the country's, or the
                    // zone question's first answer
                    $zones[$choice->value] = $severalClocks
                        ? (LeagueWizardTimezones::defaultOf($choice->data) ?? RoundTimezone::resolve(null, $choice->data))
                        : RoundTimezone::resolve(null, $choice->data);
                }
            }
        };

        $countryChoices = $view['locationCountryCode']->vars['choices'] ?? [];
        $collect(is_array($countryChoices) ? $countryChoices : []);
        $view->vars['several_clock_values'] = array_values(array_unique($values));
        // Country field value => the zone its start time is typed in - the start time's hint renames the zone when the
        // country changes on the page (templates/competition/_start_time_hint.html.twig)
        $view->vars['country_zones'] = $zones;
    }

    /**
     * The country code a sent value of the country field stands for - null for none or an unknown value
     *
     * @param FormInterface<mixed> $countryField
     */
    public static function sentCountry(FormInterface $countryField, mixed $value): null|string
    {
        if (is_string($value) === false || $value === '') {
            return null;
        }

        $choiceList = $countryField->getConfig()->getAttribute('choice_list');

        if (!$choiceList instanceof ChoiceListInterface) {
            return null;
        }

        $choice = $choiceList->getChoicesForValues([$value])[0] ?? null;

        return is_string($choice) ? $choice : null;
    }

    /**
     * "HH:MM" as typed (a browser's time input sends it so; "9:30" is accepted too) - null when it is no time of day
     */
    public static function startTime(string $value): null|string
    {
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($value), $matches) !== 1) {
            return null;
        }

        return sprintf('%02d:%s', (int) $matches[1], $matches[2]);
    }
}
