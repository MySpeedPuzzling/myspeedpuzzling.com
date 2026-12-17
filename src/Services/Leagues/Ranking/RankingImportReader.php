<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportRow;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * Reads an organiser's list of points (docs/features/leagues/ranking.md "Import"): which column is which, and every row as
 * a line of points or as a problem with its row number. Pure - nothing is looked up and nothing is written.
 */
final class RankingImportReader
{
    private const int COUNT_MAX = 10_000;
    // Excel's day numbers of 1954 - 2119; a year alone is never one
    private const int SERIAL_FROM = 20_000;
    private const int SERIAL_TO = 80_000;

    /**
     * @param list<string> $headers
     *
     * @return array<string, int> field => column
     */
    public static function columns(array $headers): array
    {
        $folded = array_map(static fn (string $header): string => trim(SearchText::fold($header), " \t:*.#"), $headers);
        $columns = [];

        foreach (RankingImportField::cases() as $field) {
            foreach ($field->headings() as $heading) {
                $column = array_search($heading, $folded, true);

                if (is_int($column) && !in_array($column, $columns, true)) {
                    $columns[$field->value] = $column;

                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * @param array<string, int> $columns
     *
     * @return list<RankingImportField> the needed ones that are in none of the columns
     */
    public static function missing(array $columns): array
    {
        return array_values(array_filter(RankingImportField::cases(), static fn (RankingImportField $field): bool => $field->isRequired() && !isset($columns[$field->value])));
    }

    /**
     * Whether 07/03/2026 is the day first (7 March); null = this file does not tell (and has such days).
     *
     * @param array<string, int> $columns
     */
    public static function dayFirst(ParticipantSheet $sheet, array $columns): null|bool
    {
        $column = $columns[RankingImportField::Day->value] ?? null;
        $unsure = false;

        foreach ($sheet->rows as $row) {
            if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-]\d{2,4}$#', trim($row[$column ?? -1] ?? ''), $parts) !== 1) {
                continue;
            }

            if ((int) $parts[1] > 12) {
                return true;
            }

            if ((int) $parts[2] > 12) {
                return false;
            }

            $unsure = $unsure || $parts[1] !== $parts[2];
        }

        return $unsure ? null : true;
    }

    /**
     * Whether "1,234" is a thousand or one and a bit - the same for the whole list, so any other number of it may tell; null =
     * none does and there are such points.
     *
     * @param array<string, int> $columns
     *
     * @return null|RankingReading::THOUSANDS|RankingReading::DECIMALS
     */
    public static function separator(ParticipantSheet $sheet, array $columns): null|string
    {
        $column = $columns[RankingImportField::Points->value] ?? null;
        $unsure = [];
        $decimal = [];
        $thousands = [];

        foreach ($sheet->rows as $row) {
            $value = self::bare($row[$column ?? -1] ?? '');

            if (preg_match('/^[1-9]\d{0,2}([.,])\d{3}$/', $value, $parts) === 1) {
                $unsure[$parts[1]] = true;
            } elseif (preg_match('/^\d{1,3}(?:([.,])\d{3})+([.,])\d+$/', $value, $parts) === 1) {
                $thousands[$parts[1]] = true;
                $decimal[$parts[1] === $parts[2] ? '' : $parts[2]] = true;
            } elseif (preg_match('/^\d+([.,])\d+$/', $value, $parts) === 1) {
                $decimal[$parts[1]] = true;
            }
        }

        foreach (array_map(strval(...), array_keys($unsure)) as $character) {
            $other = $character === ',' ? '.' : ',';

            if (isset($decimal[$character])) {
                return RankingReading::DECIMALS;
            }

            if (!isset($thousands[$character]) && !isset($decimal[$other])) {
                return null;
            }
        }

        return RankingReading::THOUSANDS;
    }

    /**
     * @param array<string, int> $columns field => column
     *
     * @return list<RankingImportRow>
     */
    public static function read(ParticipantSheet $sheet, array $columns, RankingReading $reading, DateTimeImmutable $today): array
    {
        $rows = [];
        $occurrences = [];

        foreach ($sheet->rows as $number => $cells) {
            $values = [];

            foreach ($columns as $field => $column) {
                $values[$field] = trim($cells[$column] ?? '');
            }

            $row = self::row($number, $values, $reading, $today);

            if ($row->line !== null) {
                $key = $row->line->scope();
                $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
                // The same name twice in one event: two people, told apart by their order
                $row = $occurrences[$key] === 1 ? $row : new RankingImportRow($row->number, $row->line->occurring($occurrences[$key]), $row->problems, $row->ignored);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, string> $values
     */
    private static function row(int $number, array $values, RankingReading $reading, DateTimeImmutable $today): RankingImportRow
    {
        $of = static fn (RankingImportField $field): string => $values[$field->value] ?? '';
        $name = RankingNames::turned(self::text($of(RankingImportField::Name), LeagueRankingPerson::NAME_MAX_LENGTH));
        $name = $reading->surnameFirst && !str_contains($of(RankingImportField::Name), ',') ? RankingNames::surnameLast($name) : $name;
        $event = self::text($of(RankingImportField::Event), LeagueRankingPoint::EVENT_NAME_MAX_LENGTH);
        $day = self::day($of(RankingImportField::Day), $reading->dayFirst ?? true);
        $points = self::points($of(RankingImportField::Points), $reading->separator);
        $wrong = [];

        foreach (
            [
            [RankingImportField::Name, ParticipantNameKey::of($name) === ''],
            [RankingImportField::Event, $event === ''],
            [RankingImportField::Day, $day === null || $day > $today->format('Y-m-d')],
            [RankingImportField::Points, $points === null],
            ] as [$field, $isWrong]
        ) {
            if ($isWrong) {
                $wrong[] = $field;
            }
        }

        if ($wrong !== [] || $day === null || $points === null) {
            return RankingImportRow::refused($number, $values, ...$wrong);
        }

        $place = $of(RankingImportField::Place);
        $field = $of(RankingImportField::FieldSize);

        // "12/80", "12 of 80"
        if ($field === '' && preg_match('#^(\d+)\D{1,6}(\d+)$#u', $place, $parts) === 1) {
            [$place, $field] = [$parts[1], $parts[2]];
        }

        $country = $of(RankingImportField::Country);
        $countryCode = self::country($country);
        $code = strtoupper(ltrim($of(RankingImportField::Code), '# '));
        $ignored = [];
        $read = [];

        foreach ([[RankingImportField::Place, $place, self::COUNT_MAX], [RankingImportField::FieldSize, $field, self::COUNT_MAX], [RankingImportField::Events, $of(RankingImportField::Events), LeagueRankingPoint::EVENTS_MAX]] as [$numberField, $text, $max]) {
            $value = self::number($text, $max);

            if ($value !== null) {
                $read[$numberField->value] = $value;
            } elseif ($text !== '') {
                $ignored[$numberField->value] = $text;
            }
        }

        if ($country !== '' && $countryCode === null) {
            $ignored[RankingImportField::Country->value] = $country;
        }

        return new RankingImportRow($number, new RankingImportedLine(
            name: $name,
            eventName: $event,
            day: $day,
            points: $points,
            events: $read[RankingImportField::Events->value] ?? 1,
            place: $read[RankingImportField::Place->value] ?? null,
            fieldSize: $read[RankingImportField::FieldSize->value] ?? null,
            note: self::text($of(RankingImportField::Note), LeagueRankingPoint::NOTE_MAX_LENGTH) ?: null,
            country: $countryCode,
            code: $code !== '' ? $code : null,
        ), ignored: $ignored);
    }

    private static function text(string $value, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max);
    }

    private static function bare(string $value): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{202F}]|(?:pts?|points|body|bodů)\.?$/iu', '', trim($value));
    }

    private static function points(string $value, null|string $separator): null|int
    {
        $value = self::bare($value);
        // 1,234.5 and 1.234,5; a lone comma or point is the decimal one ("69,5") - with three digits behind it as the list says
        $value = match (true) {
            preg_match('/^\d{1,3}(,\d{3})+\.\d+$/', $value) === 1, preg_match('/^\d{1,3}(,\d{3}){2,}$/', $value) === 1 => str_replace(',', '', $value),
            preg_match('/^\d{1,3}(\.\d{3})+,\d+$/', $value) === 1, preg_match('/^\d{1,3}(\.\d{3}){2,}$/', $value) === 1 => str_replace(['.', ','], ['', '.'], $value),
            $separator !== RankingReading::DECIMALS && preg_match('/^[1-9]\d{0,2}[.,]\d{3}$/', $value) === 1 => str_replace([',', '.'], '', $value),
            default => str_replace(',', '.', $value),
        };

        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1 || (float) $value * 100 > LeagueRankingPoint::POINTS_MAX) {
            return null;
        }

        return (int) round((float) $value * 100);
    }

    private static function number(string $value, int $max): null|int
    {
        if (preg_match('/^(\d+)(?:\.0+|\.|st|nd|rd|th|º|ª|e|er|re|位|人)?$/iu', $value, $parts) !== 1) {
            return null;
        }

        $number = (int) $parts[1];

        return $number >= 1 && $number <= $max ? $number : null;
    }

    private static function country(string $value): null|string
    {
        $folded = SearchText::fold($value);

        if ($folded === '') {
            return null;
        }

        $known = CountryCode::fromCode($value);

        foreach ($known === null ? CountryCode::cases() : [] as $country) {
            if (SearchText::fold($country->value) === $folded) {
                return $country->name;
            }
        }

        return $known?->name;
    }

    private static function day(string $value, bool $dayFirst): null|string
    {
        // A day cell may bring its midnight along
        $value = (string) preg_replace('/[T ]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?Z?$/', '', $value);

        if (preg_match('/^\d{5}(\.\d+)?$/', $value) === 1 && (int) $value >= self::SERIAL_FROM && (int) $value <= self::SERIAL_TO) {
            return (new DateTimeImmutable('1899-12-30'))->modify(sprintf('+%d days', (int) $value))->format('Y-m-d');
        }

        if (preg_match('#^(\d{4})[./-](\d{1,2})[./-](\d{1,2})$#', $value, $parts) === 1) {
            return self::date((int) $parts[1], (int) $parts[2], (int) $parts[3]);
        }

        if (preg_match('/^(\d{4})年(\d{1,2})月(\d{1,2})日$/u', $value, $parts) === 1) {
            return self::date((int) $parts[1], (int) $parts[2], (int) $parts[3]);
        }

        if (preg_match('#^(\d{1,2})([./-])\s?(\d{1,2})\2\s?(\d{4}|\d{2})$#', $value, $parts) === 1) {
            $year = strlen($parts[4]) === 2 ? 2000 + (int) $parts[4] : (int) $parts[4];

            // With dots the day always goes first
            return $parts[2] === '.' || $dayFirst ? self::date($year, (int) $parts[3], (int) $parts[1]) : self::date($year, (int) $parts[1], (int) $parts[3]);
        }

        // 7 March 2026, Mar 7, 2026
        foreach (['j F Y', 'j M Y', 'F j, Y', 'M j, Y', 'F j Y', 'M j Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);

            if ($date !== false && strtolower($date->format($format)) === strtolower($value)) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private static function date(int $year, int $month, int $day): null|string
    {
        return $year >= 1970 && $year <= 2100 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
