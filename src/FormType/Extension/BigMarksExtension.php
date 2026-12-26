<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * `big_marks: true` on an expanded choice: every answer is the line of form/_choice.html.twig, one under another, the whole
 * line tappable (docs/design-system/forms.md "Choices"). Drawn by the theme form/fields.html.twig, only the look changes.
 * Named at each field on purpose: the organisers' pages keep their own looks (BigMarksTest).
 */
final class BigMarksExtension extends AbstractTypeExtension
{
    /**
     * @return iterable<class-string>
     */
    public static function getExtendedTypes(): iterable
    {
        return [ChoiceType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['big_marks' => false]);
        $resolver->setAllowedTypes('big_marks', 'bool');
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['big_marks'] = $options['big_marks'];
    }
}
