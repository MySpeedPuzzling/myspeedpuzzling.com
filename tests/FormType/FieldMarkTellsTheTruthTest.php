<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\OptionsResolver\Exception\MissingOptionsException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * No field that the form refuses when it is empty may say "optional" (docs/design-system/forms.md). It sees NotBlank,
 * NotNull and IsTrue of the fields and of the form's data. What a callback, a controller or an entity refuses it cannot
 * see: such a field gets `field_mark` by hand.
 */
final class FieldMarkTellsTheTruthTest extends KernelTestCase
{
    /**
     * Form type => why it cannot be made here
     */
    private const array NOT_MADE = [];

    public function testNoNeededFieldSaysOptional(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get(FormFactoryInterface::class);
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $lies = [];
        $notMade = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../../src/FormType')->depth(0)->name('*FormType.php')->sortByName() as $file) {
            $type = 'SpeedPuzzling\\Web\\FormType\\' . $file->getBasename('.php');
            assert(is_subclass_of($type, FormTypeInterface::class));

            try {
                // Marks as if the form had both kinds
                $form = $factory->create($type, null, ['field_marks' => true]);
            } catch (MissingOptionsException) {
                $notMade[] = $file->getBasename('.php');

                continue;
            }

            $view = $form->createView();

            foreach ($form as $name => $field) {
                if ($view[$name]->vars['field_mark'] === 'optional' && $this->isRefusedEmpty($form, $field, $validator)) {
                    $lies[] = $file->getBasename('.php') . '::' . $name;
                }
            }
        }

        self::assertSame([], $lies, 'These fields say "optional" and the form refuses them empty: set `required` or `field_mark`.');
        self::assertSame(array_keys(self::NOT_MADE), $notMade);
    }

    /**
     * @param FormInterface<mixed> $form
     * @param FormInterface<mixed> $field
     */
    private function isRefusedEmpty(FormInterface $form, FormInterface $field, ValidatorInterface $validator): bool
    {
        $groups = $form->getConfig()->getOption('validation_groups');
        $groups = is_array($groups) ? $groups : [Constraint::DEFAULT_GROUP];
        $constraints = (array) $field->getConfig()->getOption('constraints');
        $dataClass = $form->getConfig()->getDataClass();
        $property = (string) $field->getPropertyPath();

        if ($dataClass !== null && class_exists($dataClass)) {
            $metadata = $validator->getMetadataFor($dataClass);
            assert($metadata instanceof ClassMetadataInterface);

            foreach ($metadata->getPropertyMetadata($property) as $propertyMetadata) {
                $constraints = [...$constraints, ...$propertyMetadata->getConstraints()];
            }
        }

        foreach ($constraints as $constraint) {
            if (
                ($constraint instanceof NotBlank && $constraint->allowNull === false || $constraint instanceof NotNull || $constraint instanceof IsTrue)
                && array_intersect($constraint->groups ?? [Constraint::DEFAULT_GROUP], $groups) !== []
            ) {
                return true;
            }
        }

        return false;
    }
}
