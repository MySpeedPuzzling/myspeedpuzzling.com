<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\FormData\CollectionFormData;
use SpeedPuzzling\Web\FormData\EditSystemCollectionFormData;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\FieldMark;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Create / edit a custom collection (docs/features/collections/types-and-look.md). The template draws the choices as
 * radio cards (collections/_form_fields.html.twig); the type, icon and colour and the people need a membership
 * (`with_look`, `with_people`).
 *
 * @extends AbstractType<CollectionFormData>
 */
final class CollectionFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label' => 'collections.form.name',
            'required' => true,
            'attr' => [
                'maxlength' => 100,
            ],
        ]);

        $builder->add('description', TextareaType::class, [
            'label' => 'collections.form.description',
            'required' => false,
            'attr' => [
                'maxlength' => 500,
                'rows' => 3,
            ],
        ]);

        if ($options['with_look'] === true) {
            $builder->add('type', EnumType::class, [
                'class' => CollectionType::class,
                'choices' => $options['types'],
                'label' => 'collections.form.type',
                'expanded' => true,
                'required' => true,
                'field_mark' => FieldMark::None, // starts with an answer
                'choice_label' => static fn (CollectionType $type): string => 'collections.type.' . $type->value . '.name',
                'choice_attr' => static fn (CollectionType $type): array => [
                    'data-icon' => $type->defaultIcon()->value,
                    'data-color' => $type->defaultColor()->value,
                ],
            ]);

            self::addLook($builder);
        }

        if ($options['with_visibility'] === true) {
            $builder->add('visibility', EnumType::class, [
                'class' => CollectionVisibility::class,
                'choices' => [CollectionVisibility::Private, CollectionVisibility::Shared, CollectionVisibility::Public],
                'label' => 'form.visibility',
                'expanded' => true,
                'required' => true,
                'field_mark' => FieldMark::None, // starts with an answer
                'choice_label' => fn(CollectionVisibility $visibility) => match ($visibility) {
                    CollectionVisibility::Private => 'collections.form.visibility.private',
                    CollectionVisibility::Public => 'collections.form.visibility.public',
                    CollectionVisibility::Shared => 'collections.form.visibility.shared',
                },
            ]);
        }

        if ($options['with_people'] === true) {
            // The player search of the sharing page (ShareCollectionFormType), drawn only once "Only people I choose"
            // is picked, so TomSelect loads only then
            $builder->add('players', TextType::class, [
                'label' => 'collections.form.people',
                'help' => 'collections.form.people_help',
                'required' => false,
                'autocomplete' => true,
                'tom_select_options' => [
                    'create' => false,
                    'persist' => false,
                    'maxItems' => CollectionViewer::MAX_PER_COLLECTION,
                    'closeAfterSelect' => true,
                    'options' => $options['chosen_people'],
                    'placeholder' => $options['people_placeholder'],
                ],
            ]);

            $builder->get('players')->addModelTransformer(new CallbackTransformer(
                static function (null|array $value): string {
                    /** @var null|array<string> $value */
                    return implode(',', $value ?? []);
                },
                static function (null|string $value): array {
                    if ($value === null || $value === '') {
                        return [];
                    }

                    return array_values(array_unique(array_filter(explode(',', $value))));
                },
            ));
        }

        // Members only: custom collections are, so a lapsed member's default would do nothing
        if ($options['with_default'] === true) {
            $builder->add('isDefault', CheckboxType::class, [
                'label' => 'collections.form.default',
                'help' => 'collections.form.default_help',
                'required' => false,
            ]);
        }
    }

    /**
     * The icon and colour radios - also on the main collection's form (EditSystemCollectionFormType)
     *
     * @template T of CollectionFormData|EditSystemCollectionFormData|null
     * @param FormBuilderInterface<T> $builder
     */
    public static function addLook(FormBuilderInterface $builder): void
    {
        $builder->add('icon', EnumType::class, [
            'class' => CollectionIcon::class,
            'label' => 'collections.form.icon',
            'expanded' => true,
            'required' => false,
            'placeholder' => false,
            'choice_label' => static fn (CollectionIcon $icon): string => 'collections.icon.' . str_replace('-', '_', $icon->value),
        ]);

        $builder->add('color', EnumType::class, [
            'class' => CollectionColor::class,
            'label' => 'collections.form.color',
            'expanded' => true,
            'required' => false,
            'placeholder' => false,
            'choice_label' => static fn (CollectionColor $color): string => 'collections.color.' . $color->value,
            'choice_attr' => static fn (CollectionColor $color): array => ['data-hex' => $color->hex()],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CollectionFormData::class,
            'with_default' => false,
            'with_look' => false,
            'with_people' => false,
            // Not for a librarian of an organization's collection (organization-collections.md O23)
            'with_visibility' => true,
            // The edit form adds the collection's own type when the form does not offer it (yet)
            'types' => CollectionType::offered(),
            // The people chosen already: TomSelect options [{value, text}]
            'chosen_people' => [],
            'people_placeholder' => '',
        ]);
        $resolver->setAllowedTypes('with_default', 'bool');
        $resolver->setAllowedTypes('with_look', 'bool');
        $resolver->setAllowedTypes('with_people', 'bool');
        $resolver->setAllowedTypes('with_visibility', 'bool');
        $resolver->setAllowedTypes('chosen_people', 'array');
        $resolver->setAllowedTypes('types', 'array');
        $resolver->setAllowedTypes('people_placeholder', 'string');
    }
}
