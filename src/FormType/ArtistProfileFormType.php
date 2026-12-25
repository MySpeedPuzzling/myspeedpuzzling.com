<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;
use SpeedPuzzling\Web\FormData\ArtistProfileFormData;
use SpeedPuzzling\Web\Value\ArtistProfileLinks;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An artist page's own details (docs/features/artists/README.md "P6"): photo (the file field is named `photo`, so
 * FormPhotoStash keeps it across a refused submit), "Remove the photo", short bio, country, up to five links (one per
 * line, each must be an http(s) address - a refused one is an error on the field, never silently dropped).
 *
 * @extends AbstractType<ArtistProfileFormData>
 */
final class ArtistProfileFormType extends AbstractType
{
    public function __construct(
        private readonly CountryChoices $countryChoices,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('photo', FileType::class, [
            'label' => 'artists.edit.form.photo',
            'help' => 'artists.edit.form.photo_help',
            'required' => false,
            'constraints' => [
                new Image(
                    maxSize: '10M',
                    mimeTypes: ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
                ),
            ],
        ]);

        $builder->add('removePhoto', CheckboxType::class, [
            'label' => 'artists.edit.form.remove_photo',
            'required' => false,
        ]);

        $builder->add('bio', TextareaType::class, [
            'label' => 'artists.edit.form.bio',
            'help' => 'artists.edit.form.bio_help',
            'help_translation_parameters' => ['%limit%' => Artist::MAX_BIO_LENGTH],
            'required' => false,
            'attr' => ['rows' => 6, 'maxlength' => Artist::MAX_BIO_LENGTH],
        ]);

        $builder->add('countryCode', ChoiceType::class, [
            'label' => 'artists.edit.form.country',
            'choices' => $this->countryChoices->choices(),
            'required' => false,
            'placeholder' => 'competition.form.country_placeholder',
            'autocomplete' => true,
            'choice_translation_domain' => false,
            'choice_attr' => CountryChoices::choiceAttr(...),
            'tom_select_options' => CountryChoices::TOM_SELECT_OPTIONS,
        ]);

        $builder->add('links', TextareaType::class, [
            'label' => 'artists.edit.form.links',
            'help' => 'artists.edit.form.links_help',
            'help_translation_parameters' => ['%limit%' => Artist::MAX_LINKS],
            'required' => false,
            'attr' => ['rows' => 5, 'spellcheck' => 'false', 'autocapitalize' => 'off', 'inputmode' => 'url', 'placeholder' => 'https://'],
            'constraints' => [
                new Callback(static function (mixed $links, ExecutionContextInterface $context): void {
                    if (is_array($links) === false) {
                        return;
                    }

                    try {
                        ArtistProfileLinks::fromList(array_values(array_filter($links, is_string(...))));
                    } catch (InvalidArtistProfile $exception) {
                        $context->buildViolation($exception->reason)
                            ->setParameter('%limit%', (string) Artist::MAX_LINKS)
                            ->setTranslationDomain('messages')
                            ->addViolation();
                    }
                }),
            ],
        ]);

        // One address per line in the textarea, a list in the form data
        $builder->get('links')->addModelTransformer(new CallbackTransformer(
            static function (null|array $links): string {
                return $links === null ? '' : implode("\n", array_filter($links, is_string(...)));
            },
            static function (null|string $text): array {
                return ArtistProfileLinks::fromText($text);
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ArtistProfileFormData::class,
        ]);
    }
}
