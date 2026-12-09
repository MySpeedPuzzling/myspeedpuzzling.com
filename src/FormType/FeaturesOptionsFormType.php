<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\FeaturesOptionsFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<FeaturesOptionsFormData>
 */
final class FeaturesOptionsFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('streakOptedOut', CheckboxType::class, [
            'label' => 'edit_profile.hide_streak',
            'help' => 'edit_profile.hide_streak_help',
            'required' => false,
        ]);

        $builder->add('rankingOptedOut', CheckboxType::class, [
            'label' => 'edit_profile.hide_ranking',
            'help' => 'edit_profile.hide_ranking_help',
            'required' => false,
        ]);

        $builder->add('timePredictionsOptedOut', CheckboxType::class, [
            'label' => 'edit_profile.hide_time_predictions',
            'help' => 'edit_profile.hide_time_predictions_help',
            'required' => false,
        ]);

        // Hidden while the xp-system flag is active.
        if ($options['show_experience_system'] === true) {
            $builder->add('experienceSystemOptedOut', CheckboxType::class, [
                'label' => 'xp_opt_out.label',
                'help' => 'xp_opt_out.help',
                'required' => false,
            ]);

            // Achievements are not XP (the XP switch leaves them on the profile) - their own switch
            $builder->add('achievementsOptedOut', CheckboxType::class, [
                'label' => 'achievements_opt_out.label',
                'help' => 'achievements_opt_out.help',
                'required' => false,
            ]);

            // Karma launches with XP (docs/features/karma.md) - its own switch, independent of the XP one
            $builder->add('karmaOptedOut', CheckboxType::class, [
                'label' => 'karma.opt_out.label',
                'help' => 'karma.opt_out.help',
                'required' => false,
            ]);
        }

        // "Hide applause" / "Hide comments" (docs/features/home-feed/phase-4-comments.md "The opt-out rules") - each with
        // its own flag, also while opted out (this is where one switches it back on)
        if ($options['show_reactions_opt_out'] === true) {
            $builder->add('reactionsOptedOut', CheckboxType::class, [
                'label' => 'reactions_opt_out.label',
                'help' => 'reactions_opt_out.help',
                'required' => false,
            ]);
        }

        if ($options['show_comments_opt_out'] === true) {
            $builder->add('commentsOptedOut', CheckboxType::class, [
                'label' => 'comments_opt_out.label',
                'help' => 'comments_opt_out.help',
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => FeaturesOptionsFormData::class,
            'show_experience_system' => false,
            'show_reactions_opt_out' => false,
            'show_comments_opt_out' => false,
        ]);

        $resolver->setAllowedTypes('show_experience_system', 'bool');
        $resolver->setAllowedTypes('show_reactions_opt_out', 'bool');
        $resolver->setAllowedTypes('show_comments_opt_out', 'bool');
    }
}
