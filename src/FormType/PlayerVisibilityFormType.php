<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\PlayerVisibilityFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<PlayerVisibilityFormData>
 */
final class PlayerVisibilityFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('isPrivate', CheckboxType::class, [
            'label' => 'forms.private_profile',
            'required' => false,
            // Where puzzle Q&A is shown (FEED_QA), the help also names comments, questions, answers and tips
            // (docs/features/home-feed/phase-5-puzzle-qa.md "Private players", D-private-help); nothing else changes
            'help' => $options['puzzle_qa_visible'] === true ? 'forms.private_profile_help_qa' : 'forms.private_profile_help',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PlayerVisibilityFormData::class,
            'puzzle_qa_visible' => false,
        ]);
        $resolver->setAllowedTypes('puzzle_qa_visible', 'bool');
    }
}
