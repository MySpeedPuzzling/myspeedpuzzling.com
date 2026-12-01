<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Value\ArtistChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A puzzle's artists in a form (docs/features/artists/README.md "Picker"): a multiple <select> the picker
 * (artist_picker_controller.js) turns into a TomSelect loading its options from `artist_autocomplete`. The data is the
 * list of submitted values in order - an artist's id, or ArtistChoices::NEW_PREFIX + a typed new name - read with
 * ArtistChoices::fromSubmitted(). Not a ChoiceType: a typed name is no known choice. Rendered by
 * templates/puzzle/_artist_picker.html.twig, which shows each value (a name for an id) again on a refused form.
 *
 * @extends AbstractType<list<string>>
 */
final class ArtistPickerType extends AbstractType
{
    public function __construct(
        private readonly GetArtists $getArtists,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        /** @var mixed $data null when the form was given no artists */
        $data = $form->getData();
        $values = ArtistChoices::fromSubmitted(is_array($data) ? $data : [])->toSubmitted();
        $names = $this->getArtists->namesByIds(array_values(array_filter(
            $values,
            static fn (string $value): bool => str_starts_with($value, ArtistChoices::NEW_PREFIX) === false,
        )));

        $selected = [];

        foreach ($values as $value) {
            if (str_starts_with($value, ArtistChoices::NEW_PREFIX)) {
                $selected[] = ['value' => $value, 'text' => substr($value, strlen(ArtistChoices::NEW_PREFIX))];
            } elseif (isset($names[$value])) {
                $selected[] = ['value' => $value, 'text' => $names[$value]];
            }
        }

        $view->vars['selected_artists'] = $selected;
        $view->vars['max_artists'] = Puzzle::MAX_ARTISTS;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'compound' => false,
            // An array is submitted - Form::submit() takes one for a non-compound field only with this option
            'multiple' => true,
            'required' => false,
            'empty_data' => [],
            'error_bubbling' => false,
        ]);
    }

    public function getBlockPrefix(): string
    {
        return 'artist_picker';
    }
}
