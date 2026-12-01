<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\FormData\ArtistClaimFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * "This is me" on an artist page and "Request your artist page" (`request: true` adds the name) -
 * docs/features/artists/README.md "P6". Full-page forms: success redirects, a refused submit answers 422.
 *
 * @extends AbstractType<ArtistClaimFormData>
 */
final class ArtistClaimFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('claimId', HiddenType::class);

        if ($options['request'] === true) {
            $builder->add('name', TextType::class, [
                'label' => 'artists.request.form.name',
                'help' => 'artists.request.form.name_help',
                'attr' => ['maxlength' => Artist::MAX_NAME_LENGTH, 'autocomplete' => 'name'],
            ]);
        }

        $builder->add('note', TextareaType::class, [
            'label' => 'artists.claim.form.note',
            'help' => 'artists.claim.form.note_help',
            'attr' => ['rows' => 5, 'maxlength' => ArtistClaim::MAX_NOTE_LENGTH],
        ]);

        $builder->add('proofUrl', TextType::class, [
            'label' => 'artists.claim.form.proof_url',
            'help' => 'artists.claim.form.proof_url_help',
            'required' => false,
            'attr' => [
                'maxlength' => ArtistClaim::MAX_PROOF_URL_LENGTH,
                'inputmode' => 'url',
                'placeholder' => 'https://',
                'autocapitalize' => 'off',
                'spellcheck' => 'false',
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ArtistClaimFormData::class,
            'request' => false,
        ]);

        $resolver->setAllowedTypes('request', 'bool');
        $resolver->setDefault('validation_groups', static fn (FormInterface $form): array => $form->getConfig()->getOption('request') === true ? ['request'] : ['Default']);
    }
}
