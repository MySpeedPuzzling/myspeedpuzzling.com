<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\CorrectEmailAddressFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<CorrectEmailAddressFormData>
 */
final class CorrectEmailAddressFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            // An empty field must reach the validator as '' (the form has novalidate), never null into a string property
            'empty_data' => '',
            'label' => 'email_confirmation.correct.address',
            'attr' => [
                'autocomplete' => 'email',
                'autocapitalize' => 'none',
                'spellcheck' => 'false',
                'enterkeyhint' => 'send',
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CorrectEmailAddressFormData::class,
        ]);
    }
}
