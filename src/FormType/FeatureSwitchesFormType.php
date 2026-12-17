<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\FeatureSwitchesFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Settings → Features (docs/features/settings.md): one switch per feature, **on = shown** - never "Hide my …".
 *
 * Its name and its fields are new on purpose (2026-12-17): a page opened before the change still posts the old
 * `features_options_form[…OptedOut]`, whose ticks meant the opposite. Never give a field here an old name back.
 *
 * @extends AbstractType<FeatureSwitchesFormData>
 */
final class FeatureSwitchesFormType extends AbstractType
{
    /**
     * Field → the key of its texts: `settings.features.<key>.label` / `.help` / `.more`
     */
    private const array FIELDS = [
        'streak' => 'streak',
        'ranking' => 'ranking',
        'timePredictions' => 'time_predictions',
        'reactions' => 'reactions',
        'comments' => 'comments',
    ];

    /** Launched together (XpFeatureGate) */
    private const array EXPERIENCE_FIELDS = [
        'experienceSystem' => 'experience_system',
        'achievements' => 'achievements',
        'karma' => 'karma',
    ];

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fields = $options['show_experience_system'] === true ? [...self::FIELDS, ...self::EXPERIENCE_FIELDS] : self::FIELDS;

        foreach ($fields as $name => $key) {
            $builder->add($name, CheckboxType::class, [
                'label' => "settings.features.$key.label",
                'help' => "settings.features.$key.help",
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => FeatureSwitchesFormData::class,
            'show_experience_system' => false,
        ]);

        $resolver->setAllowedTypes('show_experience_system', 'bool');
    }
}
