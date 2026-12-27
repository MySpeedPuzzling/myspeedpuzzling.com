<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EditLendBorrowListSettingsFormData;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<EditLendBorrowListSettingsFormData>
 */
final class EditLendBorrowListSettingsFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('visibility', EnumType::class, [
            'class' => CollectionVisibility::class,
            'label' => 'collections.form.who_sees_list',
            'required' => true,
            'expanded' => true,
            'big_marks' => true,
            'choices' => [CollectionVisibility::Private, CollectionVisibility::Public],
            'choice_label' => static fn (CollectionVisibility $visibility): string => $visibility->translationKey(),
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => EditLendBorrowListSettingsFormData::class,
        ]);
    }
}
