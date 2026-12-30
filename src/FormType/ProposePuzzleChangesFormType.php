<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\FormData\ProposePuzzleChangesFormData;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;

/**
 * @extends AbstractType<ProposePuzzleChangesFormData>
 */
final class ProposePuzzleChangesFormType extends AbstractType
{
    public function __construct(
        private readonly BrandChoicesBuilder $brandChoicesBuilder,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('names', PuzzleNamesType::class)
            ->add('recordVersion', HiddenType::class)
            // A brand id, or a typed name - the right spelling of a misspelled brand becomes a new brand
            // (ManufacturerResolver). Every brand, approved or not: the puzzle's own brand may be unapproved, and a
            // brand left out here gets typed again as a duplicate (docs/features/brand-duplicates.md)
            ->add('brand', TextType::class, [
                'label' => 'puzzle_report.form.brand',
                'help' => 'puzzle_report.form.brand_help',
                'required' => false,
                'autocomplete' => true,
                'empty_data' => '',
                'options_as_html' => true,
                'tom_select_options' => [
                    'create' => true,
                    'persist' => false,
                    'maxItems' => 1,
                    'options' => $this->brandChoicesBuilder->build(),
                    'closeAfterSelect' => true,
                    'createOnBlur' => true,
                    'searchField' => BrandChoicesBuilder::SEARCH_FIELDS,
                ],
                // brand_picker_controller.js on the field's wrapper (templates/puzzle-report/_propose_changes_form.html.twig)
                'attr' => [
                    'placeholder' => 'puzzle_report.form.brand_placeholder',
                ],
            ])
            ->add('piecesCount', IntegerType::class, [
                'label' => 'puzzle_report.form.pieces_count',
                'attr' => [
                    'min' => 10,
                    'max' => 99999,
                    'inputmode' => 'numeric',
                ],
            ])
            // Labels and help in templates/puzzle-report/_propose_changes_form.html.twig (puzzle/_code_inputs.html.twig)
            ->add('eans', CodeListType::class, [
                'numeric' => true,
                'entry_options' => ['attr' => ['placeholder' => 'puzzle_report.form.ean_placeholder']],
            ])
            ->add('brandCodes', CodeListType::class, [
                'entry_options' => ['attr' => ['placeholder' => 'puzzle_report.form.identification_number_placeholder']],
            ])
            // Shown only while the puzzle has no EAN (templates/puzzle-report/_propose_changes_form.html.twig)
            ->add('eanAbsent', CheckboxType::class, [
                'label' => 'puzzle_report.form.ean_absent',
                'help' => 'puzzle_report.form.ean_absent_help',
                'required' => false,
            ])
            // Optional - who made the picture, in order (templates/puzzle-report/_propose_changes_form.html.twig renders
            // the picker, puzzle/_artist_picker.html.twig)
            ->add('artists', ArtistPickerType::class, [
                'label' => 'puzzle_report.form.artists',
                'constraints' => [new Count(max: Puzzle::MAX_ARTISTS)],
            ])
            ->add('photo', FileType::class, [
                'label' => 'puzzle_report.form.photo',
                'required' => false,
                'attr' => [
                    'aria-describedby' => 'suggest-photo-help',
                    'accept' => 'image/jpeg,image/png,image/webp',
                ],
            ])
            // The current picture turned (picture_turn_controller.js) - its buttons are drawn by the template
            ->add('pictureTurn', HiddenType::class, [
                'required' => false,
            ]);

        if ($options['with_box_photo'] === true) {
            $builder->add('boxPhoto', FileType::class, [
                'label' => 'puzzle_report.form.box_photo',
                'required' => false,
                'attr' => [
                    'aria-describedby' => 'suggest-box-photo-help',
                    'accept' => 'image/jpeg,image/png,image/webp',
                ],
            ]);
            // A box to tick whose value is the picture it stands under - drawn by the template
            $builder->add('wrongBoxPicture', TextType::class, [
                'label' => 'puzzle_report.form.box_wrong',
                'required' => false,
            ]);
        }

        // A form rendered without the field (before the release that added it) proposes no artists
        ArtistPickerType::addShownMarker($builder, static function (mixed $data): void {
            if ($data instanceof ProposePuzzleChangesFormData) {
                $data->artists = null;
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ProposePuzzleChangesFormData::class,
            // "Picture of the box" - not while the puzzle is hidden (BoxPictureToSuggest)
            'with_box_photo' => false,
        ]);

        $resolver->setAllowedTypes('with_box_photo', 'bool');
    }
}
