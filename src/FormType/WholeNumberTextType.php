<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * A whole number in a part of a form that may be hidden (a strategy not chosen, LeagueRulesFormType): a text box with the
 * digits' keyboard. A browser refuses a form with a wrong value in `type="number"` ("1.5") and can say so only beside a
 * field that is seen - in a hidden one the button does nothing without a word. The server reads it, as IntegerType does.
 *
 * @extends AbstractType<int>
 */
final class WholeNumberTextType extends AbstractType
{
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['type'] = 'text';
        $view->vars['attr'] = ['inputmode' => 'numeric', 'autocomplete' => 'off'] + (is_array($view->vars['attr']) ? $view->vars['attr'] : []);
    }

    public function getParent(): string
    {
        return IntegerType::class;
    }
}
