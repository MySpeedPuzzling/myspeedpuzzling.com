<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\AddCataloguePuzzleFormData;
use SpeedPuzzling\Web\Services\BrandChoicesBuilder;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The moderators' "Add puzzle": the fields every moderator form shares (PuzzleRecordFormType), a brand that may be typed
 * as a new one, and "Hidden until". Every field always shows. Labels live in the template (English-only admin).
 *
 * @extends AbstractType<AddCataloguePuzzleFormData>
 */
final class AddCataloguePuzzleFormType extends AbstractType
{
    private const string HIDE_UNTIL_PICKER = '{"enableTime":true,"time_24hr":true,"dateFormat":"d.m.Y H:i","minDate":"today"}';

    public function __construct(
        private readonly BrandChoicesBuilder $brandChoicesBuilder,
    ) {
    }

    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $playerId = $options['player_id'];
        assert(is_string($playerId));

        PuzzleRecordFormType::addRecordFields($builder);
        PuzzleRecordFormType::addArtists($builder);

        $builder
            ->add('puzzleId', HiddenType::class)
            ->add('names', PuzzleNamesType::class)
            // "Suggest a change"'s brand field: every brand, approved or not, or a typed new one (brand_picker_controller.js)
            ->add('brand', TextType::class, [
                'autocomplete' => true,
                'options_as_html' => true,
                'tom_select_options' => [
                    'create' => true,
                    'persist' => false,
                    'maxItems' => 1,
                    // Also a brand whose only puzzles are hidden ones this moderator added - "add another one" keeps it
                    'options' => $this->brandChoicesBuilder->build(secretPuzzlesAddedByPlayerId: $playerId),
                    'closeAfterSelect' => true,
                    'createOnBlur' => true,
                    'searchField' => BrandChoicesBuilder::SEARCH_FIELDS,
                ],
                'attr' => ['placeholder' => 'Find a brand or type a new one'],
            ])
            ->add('hideUntil', DateTimeType::class, [
                'required' => false,
                'widget' => 'single_text',
                'html5' => false,
                'format' => 'dd.MM.yyyy HH:mm',
                'input' => 'datetime_immutable',
                'attr' => [
                    'class' => 'date-picker',
                    'autocomplete' => 'off',
                    'data-datepicker-options' => self::HIDE_UNTIL_PICKER,
                ],
            ])
            ->add('hideTimezone', TimezoneType::class, [
                'autocomplete' => true,
            ])
            ->add('hideMode', EnumType::class, [
                'class' => PuzzleHideMode::class,
                'choices' => [PuzzleHideMode::Entirely, PuzzleHideMode::ImageOnly],
                'choice_label' => static fn (PuzzleHideMode $mode): string => match ($mode) {
                    PuzzleHideMode::Entirely => 'The whole puzzle',
                    PuzzleHideMode::ImageOnly => 'Only the picture and the codes',
                },
                'expanded' => true,
            ])
            ->add('addAnother', CheckboxType::class, [
                'required' => false,
                'label' => 'Then add another one of the same brand and pieces',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => AddCataloguePuzzleFormData::class,
            'translation_domain' => false,
        ]);
        $resolver->setRequired('player_id');
        $resolver->setAllowedTypes('player_id', 'string');
    }
}
