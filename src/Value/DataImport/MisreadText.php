<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\DataImport;

/**
 * UTF-8 text that a spreadsheet opened as Windows-1252 ("NÃ©v" for "Név" - a CSV imported into Excel or Google Sheets
 * with the wrong encoding). Used for the export of an app we know only (KnownExportLayout): there the headers prove it.
 */
final readonly class MisreadText
{
    /** Windows-1252's own characters at 0x80-0x9F, by their byte; every other byte is the character of its number */
    private const array BYTES = [
        '€' => 0x80, '‚' => 0x82, 'ƒ' => 0x83, '„' => 0x84, '…' => 0x85, '†' => 0x86, '‡' => 0x87, 'ˆ' => 0x88, '‰' => 0x89,
        'Š' => 0x8A, '‹' => 0x8B, 'Œ' => 0x8C, 'Ž' => 0x8E, '‘' => 0x91, '’' => 0x92, '“' => 0x93, '”' => 0x94, '•' => 0x95,
        '–' => 0x96, '—' => 0x97, '˜' => 0x98, '™' => 0x99, 'š' => 0x9A, '›' => 0x9B, 'œ' => 0x9C, 'ž' => 0x9E, 'Ÿ' => 0x9F,
    ];

    /**
     * The text as it was written - or as it is, when it was not misread: only a text whose every character is one
     * byte, and whose bytes are valid UTF-8 again, is turned back. "Café" alone never is.
     */
    public static function repaired(string $text): string
    {
        if (preg_match('/[\x{00C2}-\x{00F4}]/u', $text) !== 1) {
            return $text;
        }

        $bytes = '';

        foreach (mb_str_split($text) as $character) {
            $byte = self::BYTES[$character] ?? mb_ord($character);

            if ($byte < 0 || $byte > 0xFF) {
                return $text;
            }

            $bytes .= chr($byte);
        }

        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : $text;
    }

    /**
     * @param array<int, array<string, mixed>> $cells a stored row: column => cell
     *
     * @return array<int, array<string, mixed>>
     */
    public static function repairedCells(array $cells): array
    {
        foreach ($cells as $column => $cell) {
            foreach (['v', 's'] as $part) {
                if (is_string($cell[$part] ?? null)) {
                    $cells[$column][$part] = self::repaired($cell[$part]);
                }
            }
        }

        return $cells;
    }
}
