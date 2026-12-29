<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\FormData\UnlistedCatalogueProposalFormData;
use SpeedPuzzling\Web\Value\PhotoUploadLimits;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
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
 * The short form of "Add to the catalogue" on an unlisted puzzle (docs/features/data-import/unlisted-puzzles.md).
 * Nothing of the add-result form is used or changed: this one has plain inputs only, so it works without JavaScript
 * and inside the site's modal. The photo of the box is required exactly as there (PuzzleBoxPhoto).
 *
 * @extends AbstractType<UnlistedCatalogueProposalFormData>
 */
final class UnlistedCatalogueProposalFormType extends AbstractType
{
    /**
     * A phone's photo as it is taken (3 - 12 MB) fits; the add form takes up to PhotoUploadLimits::MAX_PHOTO_BYTES
     * because it shrinks and uploads in the background first - this form sends the file with the request.
     */
    public const int MAX_PHOTO_BYTES = 20_000_000;

    public function __construct(
        readonly private TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $input = ['autocomplete' => 'off'];

        $builder->add('name', TextType::class, [
            'label' => 'unlisted_puzzles.catalogue.form.name',
            'required' => true,
            'attr' => [...$input, 'maxlength' => 200],
        ]);

        $builder->add('brand', TextType::class, [
            'label' => 'forms.brand',
            'required' => true,
            'attr' => [...$input, 'maxlength' => 100],
        ]);

        $builder->add('piecesCount', IntegerType::class, [
            'label' => 'forms.pieces_count',
            'required' => true,
            'attr' => [...$input, 'inputmode' => 'numeric', 'min' => 10, 'max' => 99999],
        ]);

        $builder->add('photo', FileType::class, [
            'label' => 'unlisted_puzzles.catalogue.form.photo',
            'help' => 'unlisted_puzzles.catalogue.form.photo_help',
            'help_translation_parameters' => ['%megabytes%' => intdiv(self::MAX_PHOTO_BYTES, 1_000_000)],
            // With a picture of the player's own either of the two will do: the server says it, the browser must not stop the form
            'required' => $options['own_picture'] === false,
            // The add form's rule for a box photo (which kinds of picture), with a smaller size: nothing shrinks the
            // photo in the browser here, and what is sent is one plain request
            'constraints' => [new Image(maxSize: self::MAX_PHOTO_BYTES, mimeTypes: PhotoUploadLimits::MIME_TYPES, mimeTypesMessage: PuzzleBoxPhoto::constraint()->mimeTypesMessage)],
            'attr' => ['accept' => 'image/*'],
        ]);

        if ($options['own_picture']) {
            // Never ticked for them: the picture is private until its player says otherwise
            $builder->add('useOwnPicture', CheckboxType::class, [
                'label' => 'unlisted_puzzles.catalogue.form.own_picture',
                'help' => 'unlisted_puzzles.catalogue.form.own_picture_help',
                'required' => false,
            ]);
        }

        $builder->add('ean', TextType::class, [
            'label' => 'forms.ean',
            'required' => false,
            'attr' => [...$input, 'inputmode' => 'numeric', 'maxlength' => 100],
        ]);

        if ($options['short'] === false) {
            $builder->add('brandCode', TextType::class, [
                'label' => 'forms.puzzle_identification_number',
                'required' => false,
                'attr' => [...$input, 'maxlength' => 100],
            ]);
        }

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            $form = $event->getForm();
            $data = $event->getData();

            if (!$data instanceof UnlistedCatalogueProposalFormData) {
                return;
            }

            if ($data->name === null || trim($data->name) === '') {
                $form->get('name')->addError(new FormError($this->translator->trans('form_message.puzzle_name', domain: 'validators')));
            }

            // A brand is typed here as a name: an id would be read as "that brand" - nobody types one
            if ($data->brand === null || trim($data->brand) === '' || Uuid::isValid(trim($data->brand))) {
                $form->get('brand')->addError(new FormError($this->translator->trans('form_message.puzzle_brand', domain: 'validators')));
            }

            if ($data->piecesCount === null) {
                $form->get('piecesCount')->addError(new FormError($this->translator->trans('organizer_form.pieces_required', domain: 'validators')));
            }

            // The rule of every place a new puzzle is made: never without a photo of its box
            if ($data->photo === null && $data->useOwnPicture === false && $form->get('photo')->getErrors()->count() === 0) {
                $form->get('photo')->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.form.photo_required')));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => UnlistedCatalogueProposalFormData::class,
            // The CSRF token of the unlisted pages is checked by the controller, like every action of theirs
            'csrf_protection' => false,
            // "Only a puzzle" asks for no brand code
            'short' => false,
            // The unlisted puzzle has a private picture of its player that can become the photo
            'own_picture' => false,
        ]);
        $resolver->setAllowedTypes('short', 'bool');
        $resolver->setAllowedTypes('own_picture', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'catalogue';
    }
}
