<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\Mapping\Column;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\FormData\AddCataloguePuzzleFormData;
use SpeedPuzzling\Web\FormData\EditProfileFormData;
use SpeedPuzzling\Web\FormData\EventWizardPuzzleFormData;
use SpeedPuzzling\Web\FormData\EventWizardPuzzleSlotFormData;
use SpeedPuzzling\Web\FormData\ProposePuzzleChangesFormData;
use SpeedPuzzling\Web\FormData\PuzzleAddFormData;
use SpeedPuzzling\Web\FormData\RoundPuzzleFormData;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\When;

/**
 * A text longer than its column is a database error: the page answers 500 and everything typed is gone. So a typed text
 * says its length in its form (`Length`), never longer than the column.
 *
 * Two looks at it, neither starts a kernel: a form field named like a limited text column has a Length (that catches a new
 * form by itself), and the fields that are stored under another name are compared with their column one by one.
 */
final class FormTextLengthTest extends TestCase
{
    /** #[Column] without a length */
    private const int DEFAULT_LENGTH = 255;

    /**
     * Named like a limited column, yet without a Length of its own
     */
    private const array CHECKED_ELSEWHERE = [
        // Chosen from a list: anything else than its options is a mistake of the form
        'AddCompetitionDisplayFormData::locale',
        'ArtistProfileFormData::countryCode',
        'CompetitionDisplaySettingsFormData::locale',
        'CompetitionFormData::locationCountryCode',
        'CompetitionRegistrationFormData::timezone',
        'CompetitionRoundFormData::timezone',
        'CreateOrganizationFromSeriesFormData::countryCode',
        'EditProfileFormData::country',
        'EditProfileFormData::timezone',
        'EditSellSwapListSettingsFormData::currency',
        'EventWizardDatesFormData::timezone',
        'LeagueWizardBasicsFormData::country',
        'LeagueWizardPlaceFormData::timezone',
        'LeagueWizardPlacesFormData::country',
        'LeagueWizardPuzzleGroupFormData::mode',
        'OnlineEveningFormData::timezone',
        'OrganizationFormData::countryCode',
        'PastEventFormData::locationCountryCode',
        'PuzzleAddFormData::nameLanguage',
        'PuzzleNameFormData::language',
        'PuzzleNamesFormData::nameLanguage',
        'RankingSettingsFormData::period',
        // The fingerprint of the picture shown, compared with the puzzle's before it is stored
        'ProposePuzzleChangesFormData::wrongBoxPicture',
        // The fingerprint of the entry the moderator looked at, compared with the result's own and never stored
        'MarkResultTimeFormData::fingerprint',
        // The browser's time zone, kept only when TimezoneIdentifier lists it
        'RegistrationFormData::timezone',
        // The address of a page: UrlField and the slug generators refuse one that is too long
        'CompetitionFormData::slug',
        'LeagueSettingsFormData::slug',
        'OrganizationFormData::slug',
        'RankingSettingsFormData::slug',
        // The Length stands in the form type
        'LeagueSettingsFormData::name',
        'LeagueSettingsFormData::description',
        'LeagueWizardBasicsFormData::name',
        'RankingSettingsFormData::description',
        'RankingSettingsFormData::name',
        // Only its name is that of a limited column somewhere else: its own column has no limit, or it has none at all
        'CompetitionFormData::description',
        'EditSellSwapListSettingsFormData::description',
        'EditionFormData::description',
        'FeedbackFormData::message',
        'RoundPuzzleFormData::puzzleName',
        // A callback of the form data says it
        'EventWizardRoundStartFormData::name',
        'EventWizardScheduleRowFormData::name',
        'EventWizardStageFormData::name',
        // RegistrationQuestions says it for the whole list of options
        'RegistrationQuestionOptionFormData::label',
    ];

    public function testATypedTextNamedLikeALimitedColumnHasALength(): void
    {
        $limited = self::limitedColumnNames();
        self::assertArrayHasKey('instagram', $limited);
        $without = [];

        foreach (self::classesIn('FormData') as $class) {
            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if (isset($limited[$property->getName()]) && self::isText($property) && self::maxOf($property) === null) {
                    $without[] = $class->getShortName() . '::' . $property->getName();
                }
            }
        }

        sort($without);
        $known = self::CHECKED_ELSEWHERE;
        sort($known);

        self::assertSame(
            $known,
            $without,
            'A new line: give the field #[Length(max: <its column>, maxMessage: \'organizer_form.too_long\')], or say above what checks it. A line too many above: take it away.',
        );
    }

    /**
     * @param class-string $form
     * @param class-string $entity
     */
    #[DataProvider('provideFieldsAndTheirColumns')]
    public function testAFieldIsNeverLongerThanItsColumn(string $form, string $field, string $entity, string $column): void
    {
        $max = self::maxOf(new ReflectionProperty($form, $field));

        self::assertNotNull($max, sprintf('%s::$%s has no Length', $form, $field));
        self::assertLessThanOrEqual(self::columnLength(new ReflectionProperty($entity, $column)), $max);
    }

    /**
     * @return iterable<string, array{class-string, string, class-string, string}>
     */
    public static function provideFieldsAndTheirColumns(): iterable
    {
        foreach (['name', 'city', 'facebook', 'instagram', 'twitch'] as $field) {
            yield 'profile ' . $field => [EditProfileFormData::class, $field, Player::class, $field];
        }

        // A brand or a puzzle that is not in the catalogue yet is typed into the field that otherwise holds an id
        $forms = [PuzzleAddFormData::class, RoundPuzzleFormData::class, EventWizardPuzzleFormData::class, EventWizardPuzzleSlotFormData::class];

        foreach ([...$forms, AddCataloguePuzzleFormData::class, ProposePuzzleChangesFormData::class] as $form) {
            yield $form . ' brand' => [$form, 'brand', Manufacturer::class, 'name'];
        }

        foreach ($forms as $form) {
            yield $form . ' puzzle' => [$form, 'puzzle', Puzzle::class, 'name'];
        }
    }

    /**
     * @return array<string, true>
     */
    private static function limitedColumnNames(): array
    {
        $names = [];

        foreach (self::classesIn('Entity') as $class) {
            foreach ($class->getProperties() as $property) {
                if (self::isText($property) && self::columnLength($property) !== null) {
                    $names[$property->getName()] = true;
                }
            }
        }

        return $names;
    }

    private static function columnLength(ReflectionProperty $property): null|int
    {
        $column = ($property->getAttributes(Column::class)[0] ?? null)?->newInstance();

        if ($column === null || ($column->type !== null && $column->type !== 'string')) {
            return null;
        }

        return $column->length ?? self::DEFAULT_LENGTH;
    }

    /**
     * The Length of a field, also one that counts only under a condition (`When`)
     */
    private static function maxOf(ReflectionProperty $property): null|int
    {
        foreach ($property->getAttributes(Constraint::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $constraint = $attribute->newInstance();

            foreach ([$constraint, ...($constraint instanceof When && is_array($constraint->constraints) ? $constraint->constraints : [])] as $one) {
                if ($one instanceof Length && $one->max !== null) {
                    return $one->max;
                }
            }
        }

        return null;
    }

    private static function isText(ReflectionProperty $property): bool
    {
        $type = $property->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }

    /**
     * @return iterable<ReflectionClass<object>>
     */
    private static function classesIn(string $folder): iterable
    {
        foreach (glob(__DIR__ . '/../src/' . $folder . '/*.php') ?: [] as $file) {
            $class = 'SpeedPuzzling\\Web\\' . $folder . '\\' . basename($file, '.php');

            if (class_exists($class)) {
                yield new ReflectionClass($class);
            }
        }
    }
}
