<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\FormType;

use DateTimeImmutable;
use ReflectionClass;
use SpeedPuzzling\Web\FormType\ChangeEmailFormType;
use SpeedPuzzling\Web\FormType\ContentReportFormType;
use SpeedPuzzling\Web\FormType\EditHiddenResultFormType;
use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\FormType\PartnerListingFormType;
use SpeedPuzzling\Web\Results\PartnerFinderOffer;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\PartnerKind;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormTypeInterface;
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
     * Forms of organisers and admins keep their " * Required" for now and show no marks
     */
    private const string OTHER_PAGES = '/^(?:Accept|AddCatalogue|AddModerators|AddEditions|AddLeague|Advancement|Approve|CreateOrganization|CreateVouchers|Duplicate|Edition|EventWizard|GenerateTable|League|Move|Online|Organization|Participant|Past|PuzzleMerge|Ranking|Round)|Competit|Referee/';

    public function testNoNeededFieldSaysOptional(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get(FormFactoryInterface::class);
        $validator = self::getContainer()->get(ValidatorInterface::class);
        $lies = [];
        $refused = 0;

        foreach ((new Finder())->files()->in(__DIR__ . '/../../src/FormType')->depth(0)->name('*FormType.php')->sortByName() as $file) {
            $type = 'SpeedPuzzling\\Web\\FormType\\' . $file->getBasename('.php');

            if (preg_match(self::OTHER_PAGES, $file->getBasename('.php')) === 1) {
                continue;
            }

            assert(is_subclass_of($type, FormTypeInterface::class));

            $data = $this->emptyDataOf($type);

            // Marks as if the form had both kinds
            $form = $factory->create($type, $data, [...$this->optionsOf($type), 'field_marks' => true]);

            $view = $form->createView();

            foreach ($form as $name => $field) {
                if ($this->isRefusedEmpty($form, $field, $validator) === false) {
                    continue;
                }

                $refused++;

                if ($view[$name]->vars['field_mark'] === 'optional') {
                    $lies[] = $file->getBasename('.php') . '::' . $name;
                }
            }
        }

        self::assertSame([], $lies, 'These fields say "optional" and the form refuses them empty: set `required` or `field_mark`.');
        self::assertGreaterThan(20, $refused, 'The test no longer finds what the forms refuse.');
    }

    /**
     * What a form cannot be made without
     *
     * @return array<string, mixed>
     */
    private function optionsOf(string $type): array
    {
        return match ($type) {
            ChangeEmailFormType::class => ['has_password' => true],
            ContentReportFormType::class => ['subject_type' => ReportedContentType::Player],
            EditHiddenResultFormType::class => ['kind' => HiddenResultKind::Finished],
            MessagingSettingsFormType::class => ['section' => MessagingSettingsFormType::SECTION_EMAIL],
            PartnerListingFormType::class => ['offer' => new PartnerFinderOffer(PartnerKind::cases())],
            default => [],
        };
    }

    /**
     * Some forms read their data while they are built
     *
     * @param class-string<FormTypeInterface<mixed>> $type
     */
    private function emptyDataOf(string $type): null|object
    {
        $registry = self::getContainer()->get('form.registry');

        for ($resolved = $registry->getType($type); $resolved !== null; $resolved = $resolved->getParent()) {
            $dataClass = str_replace('FormType', 'FormData', $resolved->getInnerType()::class);

            if (class_exists($dataClass)) {
                // A result starts with a day
                $needed = array_slice(
                    (new ReflectionClass($dataClass))->getConstructor()?->getParameters() ?? [],
                    0,
                    (new ReflectionClass($dataClass))->getConstructor()?->getNumberOfRequiredParameters() ?? 0,
                );

                return new $dataClass(...array_map(static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-01'), $needed));
            }
        }

        return null;
    }

    /**
     * @param FormInterface<mixed> $form
     * @param FormInterface<mixed> $field
     */
    private function isRefusedEmpty(FormInterface $form, FormInterface $field, ValidatorInterface $validator): bool
    {
        $groups = $form->getConfig()->getOption('validation_groups');
        $groups = is_array($groups) ? array_filter($groups, is_string(...)) : [Constraint::DEFAULT_GROUP];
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
