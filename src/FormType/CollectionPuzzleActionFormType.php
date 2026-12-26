<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\FormData\CollectionPuzzleActionFormData;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<CollectionPuzzleActionFormData>
 */
final class CollectionPuzzleActionFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $collections = $options['collections'] ?? [];

        /** @var array<string, array{icon: string, color: string}> $looks */
        $looks = $options['collection_looks'];
        $collectionChoices = [];
        if (is_array($collections)) {
            foreach ($collections as $name => $collectionId) {
                // The collection's look in the picker (assets/tom_select_default_option.js)
                $collectionChoices[] = [
                    'value' => $collectionId,
                    'text' => $name,
                    ...(is_string($collectionId) ? $looks[$collectionId] ?? [] : []),
                ];
            }
        }

        $builder->add('collection', TextType::class, [
            'label' => 'forms.add_puzzle_to_collection.collection',
            'help' => 'forms.add_puzzle_to_collection.collection_help',
            'required' => true,
            'autocomplete' => true,
            'tom_select_options' => [
                'create' => true,
                'persist' => false,
                'maxItems' => 1,
                'options' => $collectionChoices,
                'closeAfterSelect' => true,
                'createOnBlur' => true,
            ],
            'attr' => [
                'class' => 'form-control',
                'maxlength' => 100,
                'data-create-label' => $this->translator->trans('forms.add_puzzle_to_collection.create_new'),
            ],
        ]);

        $builder->add('collectionDescription', TextareaType::class, [
            'label' => 'collections.form.description',
            'required' => false,
            'help' => 'forms.max_characters',
            'attr' => [
                'class' => 'form-control',
                'rows' => 2,
            ],
        ]);

        if ($options['with_type'] === true) {
            $builder->add('collectionType', EnumType::class, [
                'class' => CollectionType::class,
                'choices' => CollectionType::offered(),
                'label' => 'collections.form.type',
                'required' => true,
                // Not sent = as before there was a question
                'empty_data' => CollectionType::Owned->value,
                'choice_label' => static fn (CollectionType $type): string => 'collections.type.' . $type->value . '.name',
            ]);
        }

        $builder->add('collectionVisibility', EnumType::class, [
            'class' => CollectionVisibility::class,
            'label' => 'form.visibility',
            'required' => true,
            'choice_label' => fn(CollectionVisibility $visibility) => match ($visibility) {
                CollectionVisibility::Private => 'form.visibility_private',
                CollectionVisibility::Public => 'form.visibility_public',
                CollectionVisibility::Shared => 'collection_sharing.visibility_shared',
            },
        ]);

        $builder->add('comment', TextareaType::class, [
            'label' => 'forms.add_puzzle_to_collection.comment',
            'required' => false,
            'help' => 'forms.max_characters',
            'attr' => [
                'rows' => 3,
                'maxlength' => 500,
                'placeholder' => 'forms.add_puzzle_to_collection.comment_placeholder',
            ],
        ]);

        // Without a membership puzzles go to the main collection only. Another one is sent by a form opened before the
        // membership ended; it comes back with everything filled in and the main collection in its place
        if ($options['has_active_membership'] === false) {
            $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
                $data = $event->getData();
                assert($data instanceof CollectionPuzzleActionFormData);

                if ($data->collection !== null && $data->collection !== Collection::SYSTEM_ID) {
                    $event->getForm()->get('collection')->addError(new FormError($this->translator->trans('collections.membership_required.only_main', [
                        '%collection%' => $this->translator->trans('collections.system_name'),
                    ])));
                }
            });
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            // CollectionLook::pickerLooks()
            'collection_looks' => [],
            'data_class' => CollectionPuzzleActionFormData::class,
            'collections' => [],
            // Ask what a new collection is for (the wishlist's "Add to collection…")
            'with_type' => false,
            // False = only the main collection is accepted (the controllers whose windows are members-only leave it out)
            'has_active_membership' => true,
            'csrf_protection' => false,
            // The collection may stay empty (the main one) and the rest shows only for a new collection: no star would be true
            'field_marks' => false,
        ]);

        $resolver->setAllowedTypes('collections', 'array');
        $resolver->setAllowedTypes('with_type', 'bool');
        $resolver->setAllowedTypes('has_active_membership', 'bool');
        $resolver->setAllowedTypes('collection_looks', 'array');
    }
}
