<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\AutocompletePuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\BrandCodeCheckDigit;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Options of the puzzle picker (add-time, edit-time, add-to-round and report-duplicate forms). Tom Select shows
 * `text` as HTML (`options_as_html`) and names and codes are player-typed: every value is escaped where the HTML is
 * built, like BrandChoicesBuilder does (a Twig render per option cost ~25 ms on Ravensburger's 6,000 puzzles).
 * Tom Select searches the plain-text fields of SEARCH_FIELDS - what identifies the puzzle, no markup, no labels,
 * no locale.
 */
readonly final class PuzzleChoicesBuilder
{
    /**
     * Part of the brand picker's ETag (PuzzleByBrandAutocompleteController): bump it whenever build() answers
     * differently for the same puzzles - a browser holding an older answer would otherwise get a 304 for it until
     * the next deploy changes the release in the ETag (on dev and in tests nothing else would).
     */
    public const int FORMAT_VERSION = 3;

    /**
     * Tom Select's `searchField` for these options, weighted. Its scoring (@orchidjs/sifter) adds up, per field,
     * the typed word's share of the field's length (+0.5 when the field starts with it) times the weight - one long
     * field of every name would push a puzzle with five names below a puzzle with one for the very same title. So the
     * main title is a field of its own and weighs most, the other names come next: a typed main title ranks every
     * puzzle of that title alike, however many names it has, and an exact other name beats a longer main title
     * that merely starts with it. Codes and the piece count weigh least.
     */
    public const array SEARCH_FIELDS = [
        ['field' => 'name', 'weight' => 3],
        ['field' => 'names', 'weight' => 2],
        ['field' => 'codes', 'weight' => 1],
        // Every name without its punctuation, spaced and dropped: "spiderman" finds "Spider-Man" here too
        ['field' => 'loose', 'weight' => 1],
        ['field' => 'piecesCount', 'weight' => 1],
    ];

    public function __construct(
        private ImageThumbnailTwigExtension $imageThumbnail,
        private TranslatorInterface $translator,
        private PuzzleNameLanguage $puzzleNameLanguage,
    ) {
    }

    /**
     * @param iterable<AutocompletePuzzle|PuzzleOverview> $puzzles
     *
     * @return list<array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int}>
     */
    public function build(iterable $puzzles, string $locale): array
    {
        return $this->options($puzzles, $locale, withBrand: false);
    }

    /**
     * The options of a search across every brand (PuzzleSearchAutocompleteController): each names its brand in its
     * text and carries it (`brand` - the brand picker's value, `brandName`) - the picker then selects both.
     *
     * @param iterable<PuzzleOverview> $puzzles
     *
     * @return list<array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int, brand: string, brandName: string}>
     */
    public function buildWithBrands(iterable $puzzles, string $locale): array
    {
        $puzzles = is_array($puzzles) ? array_values($puzzles) : iterator_to_array($puzzles, false);
        $options = $this->options($puzzles, $locale, withBrand: true);

        foreach ($puzzles as $index => $puzzle) {
            $options[$index]['brand'] = $puzzle->manufacturerId;
            $options[$index]['brandName'] = $puzzle->manufacturerName;
        }

        /** @var list<array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int, brand: string, brandName: string}> $options */
        return $options;
    }

    /**
     * @param iterable<AutocompletePuzzle|PuzzleOverview> $puzzles
     *
     * @return list<array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int}>
     */
    private function options(iterable $puzzles, string $locale, bool $withBrand): array
    {
        // Translated once and split around the number: the number can be highlighted as a match, the label not.
        // The label is translation markup (&nbsp;), never player input.
        [$piecesLabelBefore, $piecesLabelAfter] = explode('%count%', $this->translator->trans('pieces_count', ['%count%' => '%count%'], locale: $locale), 2) + ['', ''];
        $viewerLanguage = $this->puzzleNameLanguage->forViewer();
        $options = [];

        foreach ($puzzles as $puzzle) {
            $image = self::escape($puzzle->puzzleImage !== null
                ? $this->imageThumbnail->thumbnailUrl($puzzle->puzzleImage, 'puzzle_small')
                : '/img/placeholder-puzzle.jpg');
            $name = self::escape($puzzle->puzzleName);

            // The main title first, the name in the viewer's language after it, as in every list
            $localName = $puzzle->puzzleAlternativeNames->shownUnder($puzzle->puzzleName, $viewerLanguage);

            if ($localName !== null) {
                $name .= ' <small lang="' . self::escape((string) $localName->language) . '">(' . self::escape($localName->name) . ')</small>';
            }

            // Each code as printed on the box - a UPC with its 12th digit (EanList::display())
            $eans = implode(', ', EanList::fromStored($puzzle->puzzleEan)->display());
            $brandCodes = implode(', ', BrandCodeList::fromStored($puzzle->puzzleIdentificationNumber)->display());
            $identificationNumber = self::escape($brandCodes);
            $ean = $eans !== ''
                ? '<wbr><small class="text-muted ms-2">EAN: ' . self::escape($eans) . '</small>'
                : '';

            // A search across brands says whose puzzle it is. The dot stays with the pieces: no line starts with it
            $brand = $withBrand && $puzzle instanceof PuzzleOverview
                ? "\u{00A0}· " . '<span data-puzzle-option-brand>' . self::escape($puzzle->manufacturerName) . '</span>'
                : '';

            // The EAN stands without a space before it: <wbr> lets a narrow field break there, not in a word
            // "no-highlight" keeps Tom Select from marking a typed "pieces" in the label
            $text = <<<HTML
<div class="py-1 d-flex low-line-height">
    <div class="icon me-2"><img alt="Puzzle image" class="img-fluid rounded-2" style="max-width: 60px; max-height: 60px;" src="{$image}"></div>
    <div class="pe-1">
        <div class="mb-1">
            <span class="h6">{$name}</span>
            <small class="text-muted">{$identificationNumber}</small>
        </div>
        <div class="description"><small><span class="no-highlight">{$piecesLabelBefore}</span>{$puzzle->piecesCount}<span class="no-highlight">{$piecesLabelAfter}</span>{$brand}</small>{$ean}</div>
    </div>
</div>
HTML;

            $options[] = [
                'value' => $puzzle->puzzleId,
                'text' => $text,
                'name' => $puzzle->puzzleName,
                'names' => implode("\n", array_map(
                    static fn (PuzzleName $name): string => $name->name,
                    $puzzle->puzzleAlternativeNames->all(),
                )),
                // Searched, never shown: a brand code also matches typed with or without the EAN's check digit
                'codes' => implode("\n", array_filter(
                    [$eans, $brandCodes, implode(', ', BrandCodeCheckDigit::aliases($puzzle->puzzleEan, $puzzle->puzzleIdentificationNumber))],
                    static fn (string $codes): bool => $codes !== '',
                )),
                'loose' => self::loose($puzzle->puzzleName, $puzzle->puzzleAlternativeNames),
                'piecesCount' => $puzzle->piecesCount,
            ];
        }

        return $options;
    }

    /**
     * The names without their punctuation (SearchText::punctuationVariants() on the names as written - Tom Select
     * folds case and accents itself, and folding thousands of names here would cost a brand's whole list ~100 ms)
     */
    private static function loose(string $name, PuzzleNames $names): string
    {
        $lines = [];

        foreach ([$name, ...array_map(static fn (PuzzleName $other): string => $other->name, $names->all())] as $text) {
            $lines = [...$lines, ...SearchText::punctuationVariants($text)];
        }

        return implode("\n", array_unique($lines));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
