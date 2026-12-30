<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\OwnPuzzleFormData;
use SpeedPuzzling\Web\Value\DataImport\ImportPuzzleKey;
use SpeedPuzzling\Web\Value\PhotoUploadLimits;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A puzzle only its player sees (docs/features/data-import/unlisted-puzzles.md "Added by hand"). Nothing of the add-result
 * form is used or changed.
 *
 * @extends AbstractType<OwnPuzzleFormData>
 */
final class OwnPuzzleFormType extends AbstractType
{
    public function __construct(
        readonly private TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $input = ['autocomplete' => 'off'];

        $builder->add('name', TextType::class, [
            'label' => 'only_a_puzzle.form.name',
            'required' => true,
            'attr' => [...$input, 'maxlength' => 200],
        ]);

        // Named like the box photo of the other form: a refused form gets it back (FormPhotoStash::FIELDS)
        $builder->add('photo', FileType::class, [
            'label' => 'only_a_puzzle.form.picture',
            'required' => false,
            // Sent with the request, not in the background: the size of the short catalogue form
            'constraints' => [new Image(maxSize: UnlistedCatalogueProposalFormType::MAX_PHOTO_BYTES, mimeTypes: PhotoUploadLimits::MIME_TYPES, mimeTypesMessage: PuzzleBoxPhoto::constraint()->mimeTypesMessage)],
            // The line in the drop area (only_a_puzzle/new.html.twig)
            'attr' => ['accept' => 'image/*', 'aria-describedby' => 'own_puzzle_photo_hint'],
        ]);

        $builder->add('piecesCount', IntegerType::class, [
            'label' => 'forms.pieces_count',
            'required' => false,
            'attr' => [...$input, 'inputmode' => 'numeric', 'min' => 1, 'max' => 99999],
        ]);

        $builder->add('brand', TextType::class, [
            'label' => 'forms.brand',
            'help' => 'only_a_puzzle.form.brand_help',
            'required' => false,
            'attr' => [...$input, 'maxlength' => 100],
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $data = $event->getData();

            // Blank, also with characters nobody sees: there is nothing to know the puzzle by
            if ($data instanceof OwnPuzzleFormData && ImportPuzzleKey::of($data->name ?? '', null, null) === null) {
                $event->getForm()->get('name')->addError(new FormError($this->translator->trans('form_message.puzzle_name', domain: 'validators')));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OwnPuzzleFormData::class,
            // The CSRF token of the page is checked by the controller
            'csrf_protection' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'own_puzzle';
    }
}
