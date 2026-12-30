<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormType\Extension;

use SpeedPuzzling\Web\Value\FieldMark;
use SplFileInfo;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormErrorIterator;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Star or "optional" for the fields of a form that uses the theme form/fields.html.twig (docs/design-system/forms.md).
 * A form without that theme looks as before. Nothing here changes `required`: it also decides what the browser stops and
 * whether a list has an empty choice.
 */
final class FieldMarkExtension extends AbstractTypeExtension
{
    /**
     * @return iterable<class-string>
     */
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            // Null = worked out from the field itself
            'field_mark' => null,
            // Of the whole form: null = marks only where some fields are needed and some are not, true = always (the page
            // has more fields, written by hand), false = never
            'field_marks' => null,
            // An error takes the place of the help. True for a help that says how to write the value
            'help_stays' => false,
        ]);

        $resolver->setAllowedTypes('field_mark', ['null', FieldMark::class]);
        $resolver->setAllowedTypes('field_marks', ['null', 'bool']);
        $resolver->setAllowedTypes('help_stays', 'bool');
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $explicitMark = $options['field_mark'];
        assert($explicitMark === null || $explicitMark instanceof FieldMark);

        $view->vars['help_stays'] = $options['help_stays'];
        $view->vars['field_mark'] = ($explicitMark ?? $this->ownMark($view))->value;

        // The star is only seen
        if (
            $explicitMark === FieldMark::Needed
            && $view->vars['required'] === false
            && $view->vars['compound'] === false
            && is_array($view->vars['attr'])
        ) {
            $view->vars['attr']['aria-required'] ??= 'true';
        }

        if ($view->parent === null) {
            $fieldMarks = $options['field_marks'];
            assert($fieldMarks === null || is_bool($fieldMarks));

            $this->finishForm($view, $fieldMarks);
        }
    }

    private function ownMark(FormView $view): FieldMark
    {
        $required = $view->vars['required'] === true;
        $blockPrefixes = $view->vars['block_prefixes'];
        assert(is_array($blockPrefixes));

        if ($view->vars['disabled'] === true || in_array('hidden', $blockPrefixes, true)) {
            return FieldMark::None;
        }

        if (in_array('checkbox', $blockPrefixes, true)) {
            return $required ? FieldMark::Needed : FieldMark::None;
        }

        // A choice
        if (array_key_exists('expanded', $view->vars)) {
            if ($view->vars['multiple'] === true) {
                return FieldMark::None;
            }

            if ($view->vars['expanded'] === true) {
                return $required ? FieldMark::Needed : FieldMark::None;
            }

            // Without an empty line it always has an answer
            if ($view->vars['placeholder'] === null && $view->vars['placeholder_in_choices'] !== true) {
                return FieldMark::None;
            }
        } elseif ($view->vars['compound'] === true) {
            return FieldMark::None;
        }

        return $required ? FieldMark::Needed : FieldMark::Optional;
    }

    private function finishForm(FormView $root, null|bool $fieldMarks): void
    {
        $fields = iterator_to_array($this->fieldsOf($root), false);
        $needed = $optional = 0;
        $wrong = [];

        foreach ($fields as $field) {
            // The answers of a choice are no fields of their own: the choice says whether one is needed
            $mark = array_key_exists('expanded', $field->parent->vars ?? []) ? null : $field->vars['field_mark'] ?? null;
            $needed += in_array($mark, [FieldMark::Needed->value, FieldMark::Changes->value], true) ? 1 : 0;
            $optional += in_array($mark, [FieldMark::Optional->value, FieldMark::Changes->value], true) ? 1 : 0;

            $errors = $field->vars['errors'] ?? null;

            if ($errors instanceof FormErrorIterator && count($errors) > 0) {
                $wrong[] = $field;
            }
        }

        $showsMarks = $fieldMarks ?? ($needed > 0 && $optional > 0);

        if ($showsMarks === false) {
            foreach ($fields as $field) {
                $field->vars['field_mark'] = FieldMark::None->value;
            }
        }

        // The line above the fields (form/_fill_in.html.twig)
        $root->vars['fill_in'] = match (true) {
            $showsMarks => 'mixed',
            $fieldMarks === null && $needed === 0 && $optional > 1 => 'all_optional',
            default => null,
        };

        // The line above the button (form/_end.html.twig)
        $root->vars['wrong_fields'] = $wrong === [] ? null : [
            'count' => count($wrong),
            'first' => $wrong[0]->vars['id'],
            'all_empty' => array_all(
                $wrong,
                static fn (FormView $field): bool => array_key_exists('checked', $field->vars)
                    ? $field->vars['checked'] === false // its value is what it would send
                    // A photo that was refused is not missing: its value never comes back to the page
                    : in_array($field->vars['value'] ?? null, [null, '', []], true) && ($field->vars['data'] ?? null) instanceof SplFileInfo === false,
            ),
        ];
    }

    /**
     * @return iterable<FormView>
     */
    private function fieldsOf(FormView $view): iterable
    {
        foreach ($view->children as $child) {
            yield $child;
            yield from $this->fieldsOf($child);
        }

        // The empty row a script copies
        $prototype = $view->vars['prototype'] ?? null;

        if ($prototype instanceof FormView) {
            yield $prototype;
            yield from $this->fieldsOf($prototype);
        }
    }
}
