<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\EventCollectionFormData;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionViewers;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Both questions stay in the form while the switch is off (the page hides them) - they are asked only when it is on
 * (EventCollectionFormData), so neither is `required` for the browser.
 *
 * @extends AbstractType<EventCollectionFormData>
 */
final class EventCollectionFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('enabled', CheckboxType::class, [
                'label' => 'event_collection.settings.enabled',
                'required' => false,
            ])
            ->add('whoCanAdd', EnumType::class, [
                'class' => EventCollectionAdders::class,
                'label' => 'event_collection.settings.who_can_add',
                'choice_label' => static fn (EventCollectionAdders $adders): string => 'event_collection.settings.add.' . $adders->value,
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
            ])
            ->add('whoCanSee', EnumType::class, [
                'class' => EventCollectionViewers::class,
                'label' => 'event_collection.settings.who_can_see',
                'choice_label' => static fn (EventCollectionViewers $viewers): string => 'event_collection.settings.see.' . $viewers->value,
                'expanded' => true,
                'required' => false,
                'placeholder' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => EventCollectionFormData::class]);
    }
}
