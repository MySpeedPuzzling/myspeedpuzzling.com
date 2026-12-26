<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EditSystemCollectionFormData;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<EditSystemCollectionFormData>
 */
final class EditSystemCollectionFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['with_look'] === true) {
            CollectionFormType::addLook($builder);
        }

        $builder->add('visibility', ChoiceType::class, [
            'label' => 'form.visibility',
            'required' => true,
            'expanded' => true,
            'big_marks' => true,
            'choices' => [
                'collections.form.visibility.public' => CollectionVisibility::Public,
                'collections.form.visibility.private' => CollectionVisibility::Private,
                'collections.form.visibility.shared' => CollectionVisibility::Shared,
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EditSystemCollectionFormData::class,
            'with_look' => false,
        ]);
        $resolver->setAllowedTypes('with_look', 'bool');
    }
}
