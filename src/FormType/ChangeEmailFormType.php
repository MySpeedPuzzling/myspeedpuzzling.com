<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use SpeedPuzzling\Web\FormData\ChangeEmailFormData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<ChangeEmailFormData>
 */
final class ChangeEmailFormType extends AbstractType
{
    /**
     * @param mixed[] $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('newEmail', EmailType::class, [
                // An empty field must reach the validator as '' (the form has novalidate), never null into a string property
                'empty_data' => '',
                'label' => 'edit_profile.change_email_new',
                'attr' => [
                    'autocomplete' => 'email',
                    'autocapitalize' => 'none',
                    'spellcheck' => 'false',
                ],
            ]);

        if ($options['has_password'] === true) {
            $builder->add('currentPassword', PasswordType::class, [
                'empty_data' => '',
                'label' => 'edit_profile.change_email_current_password',
                'attr' => [
                    'autocomplete' => 'current-password',
                ],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ChangeEmailFormData::class,
            'validation_groups' => static fn (FormInterface $form): array => $form->getConfig()->getOption('has_password') === true
                ? ['Default', 'has_password']
                : ['Default'],
        ]);

        // An account that signs in with Google, Apple… only has no password to ask for
        $resolver->setRequired('has_password');
        $resolver->setAllowedTypes('has_password', 'bool');
    }
}
