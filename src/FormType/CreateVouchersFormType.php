<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\CreateVouchersFormData;
use SpeedPuzzling\Web\Value\VoucherType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Admin only, in English like the rest of the admin
 *
 * @extends AbstractType<CreateVouchersFormData>
 */
final class CreateVouchersFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('type', EnumType::class, [
            'class' => VoucherType::class,
            'choices' => [VoucherType::PercentageDiscount, VoucherType::FreeMonths],
            'choice_label' => static fn (VoucherType $type): string => $type === VoucherType::PercentageDiscount ? 'Discount for life' : 'Free months',
            'expanded' => true,
            'label' => 'What it gives',
        ]);

        $builder->add('percentage', IntegerType::class, [
            'label' => 'Discount in %',
            'help' => $options['apps_help'],
            'required' => false,
            'attr' => ['min' => 1, 'max' => 100],
        ]);

        $builder->add('months', IntegerType::class, [
            'label' => 'Free months',
            'required' => false,
            'attr' => ['min' => 1, 'max' => 24],
        ]);

        $builder->add('count', IntegerType::class, [
            'label' => 'Number of codes',
            'attr' => ['min' => 1, 'max' => CreateVouchersFormData::MAX_COUNT],
        ]);

        $builder->add('maxUses', IntegerType::class, [
            'label' => 'Players per code',
            'help' => 'More than 1 only for a discount: anybody who sees the code can use it.',
            'attr' => ['min' => 1, 'max' => CreateVouchersFormData::MAX_USES],
        ]);

        $builder->add('validUntil', DateType::class, [
            'label' => 'Can be used until',
            'help' => 'The end of that day. A discount already in use never ends.',
            'widget' => 'single_text',
            'input' => 'datetime_immutable',
            // A text field the date picker takes over (datepicker_controller.js); the posted value stays yyyy-MM-dd
            'html5' => false,
            'format' => 'yyyy-MM-dd',
            'attr' => [
                'class' => 'date-picker',
                'autocomplete' => 'off',
                'data-datepicker-options' => '{"dateFormat": "Y-m-d", "altInput": true}',
            ],
        ]);

        $builder->add('note', TextType::class, [
            'label' => 'Internal note',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CreateVouchersFormData::class,
            'translation_domain' => false,
            'apps_help' => null,
        ]);
        $resolver->setAllowedTypes('apps_help', ['null', 'string']);
    }
}
