<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\WaitingSuggestionWords;
use SpeedPuzzling\Web\Value\ProposedFieldValue;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What waits, in words: never a minus in front of a code, and "instead of" only where it is sure which one replaces which.
 */
final class WaitingSuggestionWordsTest extends KernelTestCase
{
    /**
     * @param list<string|PuzzleName> $added
     * @param list<string|PuzzleName> $removed
     */
    #[DataProvider('values')]
    public function testWhatComesAndWhatGoes(string $expected, PuzzleProposalField $field, array $added, array $removed, string $locale = 'en'): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $translator->setLocale($locale);

        self::assertSame($expected, new WaitingSuggestionWords($translator)->line([new ProposedFieldValue($field, $added, $removed)]));
    }

    /**
     * @return iterable<string, array{0: string, 1: PuzzleProposalField, 2: list<string|PuzzleName>, 3: list<string|PuzzleName>, 4?: string}>
     */
    public static function values(): iterable
    {
        $code = PuzzleProposalField::IdentificationNumber;

        yield 'one for one' => ['19432-A instead of 19432', $code, ['19432-A'], ['19432']];
        yield 'one for one, a barcode' => ['4005555011897 instead of 4005556147090', PuzzleProposalField::Ean, ['4005555011897'], ['4005556147090']];
        yield 'only comes' => ['19432-A', $code, ['19432-A'], []];
        yield 'only goes' => ['remove 19432', $code, [], ['19432']];
        yield 'two come, one goes' => ['19432-A, 19432-B, remove 19432', $code, ['19432-A', '19432-B'], ['19432']];
        yield 'one comes, two go' => ['19432-A, remove 19432, remove 19433', $code, ['19432-A'], ['19432', '19433']];
        // A Polish name does not replace the German one
        yield 'names' => ['Zima (Polish), remove Winter (German)', PuzzleProposalField::AlternativeNames, [new PuzzleName('Zima', 'pl')], [new PuzzleName('Winter', 'de')]];
        yield 'the title' => ['Winter Harbour (main title)', PuzzleProposalField::Name, ['Winter Harbour'], []];
        yield 'its language' => ['German (language of the main title)', PuzzleProposalField::NameLanguage, ['de'], []];

        // One comes and one goes, one only goes, and several at once: what goes is told from what comes in every language
        foreach (
            [
            'cs' => ['B místo A', 'odebrat A', 'B, C, odebrat A'],
            'de' => ['B statt A', 'Entfernen von A', 'B, C, Entfernen von A'],
            'es' => ['B en lugar de A', 'quitar A', 'B, C, quitar A'],
            'fr' => ['B au lieu de A', 'supprimer A', 'B, C, supprimer A'],
            'ja' => ['Aの代わりにB', 'A（削除）', 'B, C, A（削除）'],
            ] as $locale => [$changed, $removed, $several]
        ) {
            yield 'one for one, ' . $locale => [$changed, $code, ['B'], ['A'], $locale];
            yield 'only goes, ' . $locale => [$removed, $code, [], ['A'], $locale];
            yield 'several, ' . $locale => [$several, $code, ['B', 'C'], ['A'], $locale];
        }
    }
}
