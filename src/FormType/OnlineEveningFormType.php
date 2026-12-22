<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\OnlineEveningFormData;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "An online evening" on one page (creation-wizard.md "An online evening"): the name, the day, the rounds
 * (OnlineEveningRoundFormType, up to OnlineEveningFormData::MAX_ROUNDS - the page shows the first ones and keeps the rest
 * as `<template>`s, so only the rounds shown are sent) and how people take part. `timezone` only when `ask_timezone`
 * (a country with several clocks, or none); `series` only when the organisation has online series the player may add
 * dates to. It ends as the wizard's Review: Publish (also Enter) or Keep as draft (`_publish.html.twig`, `action`).
 *
 * @extends AbstractType<OnlineEveningFormData>
 */
final class OnlineEveningFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var string $competitionId */
        $competitionId = $options['competition_id'];

        $builder->add('draftId', HiddenType::class);

        $builder->add('name', TextType::class, [
            'label' => 'event_wizard_evening.name',
            'attr' => ['autocomplete' => 'off', 'maxlength' => 255],
        ]);

        $builder->add('day', DateType::class, [
            'label' => 'event_wizard.basics.date',
            'widget' => 'single_text',
            'format' => 'dd.MM.yyyy',
            'html5' => false,
            'input' => 'datetime_immutable',
            'input_format' => 'd.m.Y',
        ]);

        if ($options['ask_timezone'] === true) {
            // Every IANA zone, the country's own first - the league wizard's list and labels, as Basics asks it
            $builder->add('timezone', ChoiceType::class, [
                'label' => 'event_wizard.basics.timezone',
                'placeholder' => false,
                'choices' => LeagueWizardTimezones::choices(),
                'preferred_choices' => LeagueWizardTimezones::ofCountry(is_string($options['country']) ? $options['country'] : null),
                'choice_translation_domain' => false,
            ]);
        }

        $builder->add('rounds', CollectionType::class, [
            'entry_type' => OnlineEveningRoundFormType::class,
            'entry_options' => ['competition_id' => $competitionId],
            'allow_add' => true,
            'allow_delete' => true,
            'label' => false,
        ]);

        $builder->add('cameraMode', EnumType::class, [
            'class' => OnlineCameraMode::class,
            'expanded' => true,
            'label' => 'online_rounds.settings.camera_mode.label',
            'choices' => [OnlineCameraMode::Required, OnlineCameraMode::None],
            'choice_label' => static fn (OnlineCameraMode $mode): string => 'online_rounds.settings.camera_mode.' . $mode->value,
        ]);

        $builder->add('description', TextareaType::class, [
            'label' => 'competition.form.description',
            'required' => false,
            'attr' => ['rows' => 3],
        ]);

        /** @var list<ManagedSeries> $seriesChoices */
        $seriesChoices = $options['series_choices'];

        if ($seriesChoices !== []) {
            $names = [];

            foreach ($seriesChoices as $series) {
                $names[$series->id] = $series->name . match (true) {
                    $series->isDraft => ' (' . $this->translator->trans('restructure.draft_mark') . ')',
                    $series->isApproved === false => ' (' . $this->translator->trans('restructure.pending_mark') . ')',
                    default => '',
                };
            }

            $builder->add('series', ChoiceType::class, [
                'label' => 'event_wizard.review.series',
                'required' => false,
                'placeholder' => 'event_wizard.review.series_none',
                'choices' => array_flip($names),
                'choice_translation_domain' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OnlineEveningFormData::class,
            'ask_timezone' => false,
            'country' => null,
            'series_choices' => [],
        ]);
        $resolver->setRequired('competition_id');
        $resolver->setAllowedTypes('competition_id', 'string');
        $resolver->setAllowedTypes('ask_timezone', 'bool');
        $resolver->setAllowedTypes('series_choices', 'array');
    }
}
