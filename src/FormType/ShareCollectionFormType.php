<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * "Who can see this collection": the player picker of the private profile allow list
 * (AllowPrivateProfileViewersFormType) - a TomSelect text input fed by player_search_autocomplete, wrapped by the
 * template in the player-search-autocomplete Stimulus controller, submitted as comma-separated ids.
 *
 * @extends AbstractType<ShareCollectionFormData>
 */
final class ShareCollectionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('players', TextType::class, [
            'label' => 'collection_sharing.add_label',
            'help' => 'collection_sharing.add_help',
            'required' => false,
            'autocomplete' => true,
            'tom_select_options' => [
                'create' => false,
                'persist' => false,
                'maxItems' => 10,
                'closeAfterSelect' => true,
            ],
        ]);

        $builder->get('players')->addModelTransformer(new CallbackTransformer(
            static function (null|array $value): string {
                /** @var null|array<string> $value */
                return implode(',', $value ?? []);
            },
            static function (null|string $value): array {
                if ($value === null || $value === '') {
                    return [];
                }

                return array_values(array_unique(array_filter(explode(',', $value))));
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ShareCollectionFormData::class,
        ]);
    }
}
