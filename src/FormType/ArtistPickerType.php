<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Value\ArtistChoices;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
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
    public const string SHOWN_MARKER = 'artistsShown';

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
        $picked = $this->getArtists->pickedByIds(array_values(array_filter(
            $values,
            static fn (string $value): bool => str_starts_with($value, ArtistChoices::NEW_PREFIX) === false,
        )));

        $selected = [];

        foreach ($values as $value) {
            if (str_starts_with($value, ArtistChoices::NEW_PREFIX)) {
                $selected[] = ['value' => $value, 'text' => substr($value, strlen(ArtistChoices::NEW_PREFIX))];
            } elseif (isset($picked[$value])) {
                // The count shows on the chosen artist like on the options - a known artist, not a name just typed
                $selected[] = ['value' => $value, 'text' => $picked[$value]['name'], 'count' => $picked[$value]['count']];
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

    /**
     * An empty picker posts nothing - like a form rendered without the field at all (open while the release that
     * added it went out). A hidden `artistsShown` = 1 next to the picker tells them apart: without it the form's
     * artists are left out ($forget sets them to "keep"), so an old form never removes every artist.
     *
     * @template TData
     *
     * @param FormBuilderInterface<TData> $builder
     * @param callable(mixed): void $forget
     */
    public static function addShownMarker(FormBuilderInterface $builder, callable $forget): void
    {
        $builder->add(self::SHOWN_MARKER, HiddenType::class, [
            'mapped' => false,
            'data' => '1',
        ]);

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($forget): void {
            if ($event->getForm()->get(self::SHOWN_MARKER)->getData() !== '1') {
                $forget($event->getData());
            }
        });
    }

    public function getBlockPrefix(): string
    {
        return 'artist_picker';
    }
}
