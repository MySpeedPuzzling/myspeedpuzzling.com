<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\GalleryFormData;
use SpeedPuzzling\Web\Value\FieldMark;
use SpeedPuzzling\Web\Value\GalleryLimits;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * An album's words and - on New - who sees it (docs/features/galleries.md §6.2 `_form`): the four visibilities as
 * radio rows with a hint each (GalleryVisibility::offeredForAlbums())
 *
 * @extends AbstractType<GalleryFormData>
 */
final class GalleryFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'label' => 'gallery.form.title',
            'required' => true,
            'attr' => ['maxlength' => GalleryLimits::TITLE_MAX, 'autocomplete' => 'off'],
        ]);

        $builder->add('description', TextareaType::class, [
            'label' => 'gallery.form.description',
            'required' => false,
            'attr' => ['maxlength' => GalleryLimits::DESCRIPTION_MAX, 'rows' => 3],
        ]);

        if ($options['with_visibility'] === true) {
            $builder->add('visibility', EnumType::class, [
                'class' => GalleryVisibility::class,
                'choices' => GalleryVisibility::offeredForAlbums(),
                'expanded' => true,
                'field_mark' => FieldMark::None, // starts with an answer
                'label' => 'gallery.form.visibility',
                'choice_label' => static fn (GalleryVisibility $visibility): string => 'gallery.visibility.' . $visibility->value,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => GalleryFormData::class,
            'with_visibility' => false,
        ]);
        $resolver->setAllowedTypes('with_visibility', 'bool');
    }
}
