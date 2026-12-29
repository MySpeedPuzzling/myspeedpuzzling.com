<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\FormData\PuzzleRecordFormData;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Value\BoxPictureChoice;
use SpeedPuzzling\Web\Value\PictureAnswer;
use SpeedPuzzling\Web\Value\PuzzleBoxPhoto;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;

/**
 * A puzzle's whole catalogue record: the review of a change request and a moderator's direct edit.
 * Labels and help live in the template (English-only admin).
 *
 * @extends AbstractType<PuzzleRecordFormData>
 */
final class PuzzleRecordFormType extends AbstractType
{
    public function __construct(
        private readonly GetManufacturers $getManufacturers,
    ) {
    }

    /**
     * @param array{picture_answers: list<PictureAnswer>, with_artists: bool, artists_shown_marker: bool, with_box_picture: bool} $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Every brand, approved or not - the puzzle's own brand may be unapproved.
        // Keyed by id: two brands of the same name and count must not swallow each other as label keys
        $manufacturerLabels = [];
        foreach ($this->getManufacturers->allIncludingUnapproved() as $manufacturer) {
            $manufacturerLabels[$manufacturer->manufacturerId] = "{$manufacturer->manufacturerName} ({$manufacturer->puzzlesCount})"
                . ($manufacturer->manufacturerApproved ? '' : ' - not approved');
        }

        self::addNamesEditor($builder);
        self::addRecordFields($builder);

        $builder->add('manufacturerId', ChoiceType::class, [
            'autocomplete' => true,
            'choices' => array_keys($manufacturerLabels),
            'choice_label' => static fn (string $manufacturerId): string => $manufacturerLabels[$manufacturerId],
        ]);

        // The direct edit and the change request review - without the field the record keeps its artists
        // (PuzzleRecordValues::$artists null)
        if ($options['with_artists']) {
            self::addArtists($builder);
        }

        // The change request review got the field later than the direct edit: a review rendered without it (before
        // that release) posts no artists - read as "keep them", never as "remove them all"
        if ($options['with_artists'] && $options['artists_shown_marker']) {
            ArtistPickerType::addShownMarker($builder, static function (mixed $data): void {
                if ($data instanceof PuzzleRecordFormData) {
                    $data->artists = null;
                }
            });
        }

        // The direct edit only, and not while the puzzle or its picture is hidden (docs/features/puzzle-pictures.md)
        if ($options['with_box_picture']) {
            $builder
                ->add('boxPicture', EnumType::class, [
                    'class' => BoxPictureChoice::class,
                    'choices' => [BoxPictureChoice::Keep, BoxPictureChoice::Remove],
                    'choice_label' => static fn (BoxPictureChoice $choice): string => match ($choice) {
                        BoxPictureChoice::Remove => 'Remove',
                        default => 'Keep current',
                    },
                    'expanded' => true,
                    // No radios while there is no box picture to keep or remove
                    'empty_data' => BoxPictureChoice::Keep->value,
                ])
                ->add('boxPhoto', FileType::class, [
                    'required' => false,
                    'constraints' => [PuzzleBoxPhoto::constraint()],
                ])
                ->add('boxPictureShown', HiddenType::class, ['required' => false]);
        }

        // Without a proposed image there is nothing to choose - the current one stays unless a photo is uploaded
        // (their words: templates/admin/_picture_answer.html.twig)
        if ($options['picture_answers'] !== []) {
            $builder
                ->add('image', EnumType::class, [
                    'class' => PictureAnswer::class,
                    'choices' => $options['picture_answers'],
                    'choice_label' => false,
                    'expanded' => true,
                ])
                ->add('boxPictureShown', HiddenType::class, ['required' => false]);
        }
    }

    /**
     * Every name of the puzzle (templates/puzzle/_names_editor.html.twig, in the record form's names card
     * templates/admin/_puzzle_record_names.html.twig) and the version of the record the form was loaded with - the
     * handler refuses a save over a newer one (PuzzleRecordVersion).
     *
     * @template TData
     *
     * @param FormBuilderInterface<TData> $builder
     */
    public static function addNamesEditor(FormBuilderInterface $builder): void
    {
        $builder
            ->add('names', PuzzleNamesType::class)
            ->add('recordVersion', HiddenType::class);
    }

    /**
     * The record's fields every moderator form shares - pieces, codes, a new photo and the note. The names come
     * from addNamesEditor(); the brand differs: the record form picks any brand, the approval settles a new one
     * (ApprovePuzzleFormType).
     *
     * @template TData
     *
     * @param FormBuilderInterface<TData> $builder
     */
    public static function addRecordFields(FormBuilderInterface $builder): void
    {
        $builder
            ->add('piecesCount', IntegerType::class, [
                'attr' => [
                    'min' => 1,
                    'inputmode' => 'numeric',
                ],
            ])
            ->add('eans', CodeListType::class, [
                'numeric' => true,
            ])
            ->add('brandCodes', CodeListType::class)
            // "The box has no barcode (EAN)" - its own card next to the EAN (admin/_puzzle_record_fields.html.twig)
            ->add('eanAbsent', CheckboxType::class, [
                'required' => false,
                'label' => 'The box has no barcode - checked and confirmed',
            ])
            ->add('puzzlePhoto', FileType::class, [
                'required' => false,
                'constraints' => [PuzzleBoxPhoto::constraint()],
            ])
            ->add('note', TextareaType::class, [
                'required' => false,
                'attr' => [
                    'rows' => 2,
                ],
            ]);
    }

    /**
     * The artists in order (ArtistPickerType) - a form with the field saves them, an empty one removes them all.
     *
     * @template TData
     *
     * @param FormBuilderInterface<TData> $builder
     */
    public static function addArtists(FormBuilderInterface $builder): void
    {
        $builder->add('artists', ArtistPickerType::class, [
            'constraints' => [new Count(max: Puzzle::MAX_ARTISTS)],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PuzzleRecordFormData::class,
            'translation_domain' => false,
            // What may become of a change request's picture (PuzzleChangeRequestOverview::pictureAnswers()), none without one
            'picture_answers' => [],
            'with_artists' => false,
            // ArtistPickerType::addShownMarker() - the change request review
            'artists_shown_marker' => false,
            // The card "Box picture"
            'with_box_picture' => false,
        ]);

        $resolver->setAllowedTypes('picture_answers', PictureAnswer::class . '[]');
        $resolver->setAllowedTypes('with_artists', 'bool');
        $resolver->setAllowedTypes('artists_shown_marker', 'bool');
        $resolver->setAllowedTypes('with_box_picture', 'bool');
    }
}
