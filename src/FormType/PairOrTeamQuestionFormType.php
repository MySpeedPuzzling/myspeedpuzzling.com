<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\PairOrTeamQuestionFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<PairOrTeamQuestionFormData>
 */
final class PairOrTeamQuestionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('asksPeople', CheckboxType::class, ['label' => 'registration_question.pair_or_team.asks_people', 'required' => false]);
        $builder->add('asksTeamName', CheckboxType::class, ['label' => 'registration_question.pair_or_team.asks_name', 'required' => false]);

        /** @var array<string, string> $rounds */
        $rounds = $options['rounds'];

        // A question that is there stays with its round
        if ($rounds !== []) {
            $builder->add('roundIds', ChoiceType::class, [
                'label' => 'registration_question.pair_or_team.which_rounds',
                'choices' => array_keys($rounds),
                'choice_label' => static fn (string $id): string => $rounds[$id],
                'choice_translation_domain' => false,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PairOrTeamQuestionFormData::class,
            // Those that can be asked, id => name
            'rounds' => [],
        ]);
        $resolver->setAllowedTypes('rounds', 'array');
    }
}
