<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use Imagick;
use ImagickDraw;
use ImagickPixel;

/**
 * The fonts of the Puzzled share cards (PuzzledCardRenderer) and how a text is drawn in them without a single box
 * ("tofu"): Rubik has no CJK glyphs and Noto Sans JP's subset (assets/fonts/NotoSansJP/README.md) no Cyrillic, so a
 * text is cut into runs by what each font really has - its `cmap` table, read here - in a fixed order per weight:
 * Rubik, then Noto Sans JP, then the base image's Droid Sans Fallback (Hangul, rare Han; absent outside the container).
 * A character no font has (an emoji in a name) is left out - never drawn as a box. Chosen by the letters, never by the
 * locale: an English-speaking player can have a Japanese name.
 *
 * Stateless apart from the parsed cmaps, which are the files' own constant data (worker mode safe: no request state).
 */
final class PuzzledCardFonts
{
    public const string BLACK = 'black';
    public const string BOLD = 'bold';
    public const string MEDIUM = 'medium';
    public const string REGULAR = 'regular';

    private const string FONTS = __DIR__ . '/../../../assets/fonts';
    public const string DROID_FALLBACK = '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf';

    /**
     * ICU's grouping separators (fr, cs: narrow no-break space) where Rubik has none - drawn as the no-break space
     */
    private const array REPLACEMENTS = [
        "\u{202F}" => "\u{00A0}",
        "\u{2009}" => "\u{00A0}",
    ];

    /** @var array<string, array<int, true>> */
    private static array $coverage = [];

    /**
     * The fonts tried in order for a weight
     *
     * @return list<string>
     */
    public static function chain(string $weight): array
    {
        $chain = match ($weight) {
            self::BLACK => [self::FONTS . '/Rubik/Rubik-Black.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Bold.ttf'],
            self::BOLD => [self::FONTS . '/Rubik/Rubik-Bold.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Bold.ttf'],
            self::MEDIUM => [self::FONTS . '/Rubik/Rubik-Medium.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Regular.ttf'],
            default => [self::FONTS . '/Rubik/Rubik-Regular.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Regular.ttf'],
        };

        if (is_file(self::DROID_FALLBACK)) {
            $chain[] = self::DROID_FALLBACK;
        }

        return $chain;
    }

    /**
     * The text as it is drawn: the separators Rubik lacks swapped, line breaks and runs of spaces folded
     */
    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strtr($text, self::REPLACEMENTS)));
    }

    /**
     * The text cut into runs of one font each; a character no font of the chain has is left out
     *
     * @return list<array{string, string}> the run's text and its font file
     */
    public static function runs(string $text, string $weight): array
    {
        $chain = self::chain($weight);
        $runs = [];
        $current = '';
        $currentFont = null;

        // What no font has is left out first, so the spaces around it fold into one
        $drawable = '';

        foreach (mb_str_split(self::normalize($text)) as $character) {
            if (self::fontFor($character, $chain) !== null) {
                $drawable .= $character;
            }
        }

        foreach (mb_str_split(self::normalize($drawable)) as $character) {
            // Every character left has a font (the filter above); normalize() only turns spaces into spaces
            $font = self::fontFor($character, $chain) ?? $chain[0];

            // A space belongs to the run it is in - never a run of its own in another font
            if ($character === ' ' && $currentFont !== null) {
                $font = $currentFont;
            }

            if ($font !== $currentFont && $current !== '') {
                $runs[] = [$current, $currentFont];
                $current = '';
            }

            $current .= $character;
            $currentFont = $font;
        }

        if ($current !== '') {
            $runs[] = [$current, $currentFont];
        }

        return $runs;
    }

    /**
     * The characters of the text no font of the weight's chain has (they would be left out)
     *
     * @return list<string>
     */
    public static function missing(string $text, string $weight): array
    {
        $chain = self::chain($weight);
        $missing = [];

        foreach (mb_str_split(self::normalize($text)) as $character) {
            if (self::fontFor($character, $chain) === null) {
                $missing[] = $character;
            }
        }

        return array_values(array_unique($missing));
    }

    public static function has(string $fontFile, string $character): bool
    {
        return isset(self::coverage($fontFile)[mb_ord($character)]);
    }

    /**
     * How wide the text is drawn at $size, each run measured in its own font
     */
    public static function width(string $text, string $weight, float $size, float $letterSpacing = 0.0): float
    {
        $canvas = new Imagick();
        $canvas->newImage(1, 1, 'none');
        $width = 0.0;

        foreach (self::runs($text, $weight) as [$run, $file]) {
            /** @var array{textWidth: float} $metrics */
            $metrics = $canvas->queryFontMetrics(self::draw($file, $size, '#000000', $letterSpacing), $run);
            $width += $metrics['textWidth'];
        }

        $canvas->clear();

        return $width;
    }

    /**
     * The ascent and descent of the weight's first font at $size - the line every run sits on
     *
     * @return array{float, float} ascent (positive), descent (positive)
     */
    public static function lineMetrics(string $weight, float $size): array
    {
        $canvas = new Imagick();
        $canvas->newImage(1, 1, 'none');
        /** @var array{ascender: float, descender: float} $metrics */
        $metrics = $canvas->queryFontMetrics(self::draw(self::chain($weight)[0], $size, '#000000'), 'Xg');
        $canvas->clear();

        return [$metrics['ascender'], abs($metrics['descender'])];
    }

    /**
     * Draws the text with its left end at $x and its baseline at $baseline, run by run
     */
    public static function annotate(Imagick $image, string $text, string $weight, float $size, string $color, float $x, float $baseline, float $letterSpacing = 0.0): void
    {
        $canvas = new Imagick();
        $canvas->newImage(1, 1, 'none');

        foreach (self::runs($text, $weight) as [$run, $file]) {
            $draw = self::draw($file, $size, $color, $letterSpacing);
            $image->annotateImage($draw, $x, $baseline, 0, $run);
            /** @var array{textWidth: float} $metrics */
            $metrics = $canvas->queryFontMetrics($draw, $run);
            $x += $metrics['textWidth'];
        }

        $canvas->clear();
    }

    /**
     * The longest start of the text that fits $maxWidth with an ellipsis after it (the whole text when it fits)
     */
    public static function ellipsize(string $text, string $weight, float $size, float $maxWidth, float $letterSpacing = 0.0): string
    {
        $text = self::normalize($text);

        if (self::width($text, $weight, $size, $letterSpacing) <= $maxWidth) {
            return $text;
        }

        $letters = mb_str_split($text);

        while ($letters !== []) {
            array_pop($letters);
            $candidate = rtrim(implode('', $letters)) . '…';

            if (self::width($candidate, $weight, $size, $letterSpacing) <= $maxWidth) {
                return $candidate;
            }
        }

        return '…';
    }

    /**
     * The text broken into lines no wider than $maxWidth, at most $maxLines - the last one then ends with an ellipsis.
     * Breaks between words; a text without spaces (Japanese) between letters.
     *
     * @return list<string>
     */
    public static function wrap(string $text, string $weight, float $size, float $maxWidth, int $maxLines): array
    {
        $text = self::normalize($text);

        if ($text === '') {
            return [];
        }

        $fits = static fn (string $line): bool => self::width($line, $weight, $size) <= $maxWidth;
        $lines = [];
        $line = '';

        foreach (explode(' ', $text) as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;

            if ($fits($candidate)) {
                $line = $candidate;

                continue;
            }

            if ($line !== '') {
                $lines[] = $line;
                $line = '';
            }

            if ($fits($word)) {
                $line = $word;

                continue;
            }

            foreach (mb_str_split($word) as $letter) {
                if ($line !== '' && $fits($line . $letter) === false) {
                    $lines[] = $line;
                    $line = '';
                }

                $line .= $letter;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        if (count($lines) <= $maxLines) {
            return $lines;
        }

        $kept = array_slice($lines, 0, $maxLines - 1);
        $kept[] = self::ellipsize(implode(' ', array_slice($lines, $maxLines - 1)), $weight, $size, $maxWidth);

        return $kept;
    }

    private static function draw(string $file, float $size, string $color, float $letterSpacing = 0.0): ImagickDraw
    {
        $draw = new ImagickDraw();
        $draw->setFont($file);
        $draw->setFontSize($size);
        $draw->setFillColor(new ImagickPixel($color));
        $draw->setTextAntialias(true);
        $draw->setTextEncoding('UTF-8');

        if ($letterSpacing !== 0.0) {
            $draw->setTextKerning($letterSpacing);
        }

        return $draw;
    }

    /**
     * @param list<string> $chain
     */
    private static function fontFor(string $character, array $chain): null|string
    {
        foreach ($chain as $file) {
            if (self::has($file, $character)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * The code points the font maps (its cmap: format 4 or 12 of the Windows platform)
     *
     * @return array<int, true>
     */
    private static function coverage(string $fontFile): array
    {
        if (isset(self::$coverage[$fontFile])) {
            return self::$coverage[$fontFile];
        }

        $data = is_file($fontFile) ? file_get_contents($fontFile) : false;
        self::$coverage[$fontFile] = $data === false ? [] : self::parseCmap($data);

        return self::$coverage[$fontFile];
    }

    /**
     * @return array<int, true>
     */
    private static function parseCmap(string $data): array
    {
        $u16 = static function (int $at) use ($data): int {
            $value = unpack('n', $data, $at)[1] ?? 0;

            return is_int($value) ? $value : 0;
        };
        $u32 = static function (int $at) use ($data): int {
            $value = unpack('N', $data, $at)[1] ?? 0;

            return is_int($value) ? $value : 0;
        };

        $tables = $u16(4);
        $cmap = null;

        for ($i = 0; $i < $tables; $i++) {
            $record = 12 + 16 * $i;

            if (substr($data, $record, 4) === 'cmap') {
                $cmap = $u32($record + 8);

                break;
            }
        }

        if ($cmap === null) {
            return [];
        }

        $best = null;
        $bestFormat = 0;

        for ($i = 0, $count = $u16($cmap + 2); $i < $count; $i++) {
            $platform = $u16($cmap + 4 + 8 * $i);
            $encoding = $u16($cmap + 6 + 8 * $i);
            $offset = $cmap + $u32($cmap + 8 + 8 * $i);
            $format = $u16($offset);

            if ($format === 12 && ($platform === 3 || $platform === 0)) {
                $best = $offset;
                $bestFormat = 12;

                break;
            }

            if ($format === 4 && $bestFormat === 0 && (($platform === 3 && $encoding === 1) || $platform === 0)) {
                $best = $offset;
                $bestFormat = 4;
            }
        }

        $covered = [];

        if ($best === null) {
            return $covered;
        }

        if ($bestFormat === 12) {
            for ($i = 0, $groups = $u32($best + 12); $i < $groups; $i++) {
                $group = $best + 16 + 12 * $i;
                $glyph = $u32($group + 8);

                for ($code = $u32($group), $end = $u32($group + 4); $code <= $end; $code++, $glyph++) {
                    if ($glyph !== 0) {
                        $covered[$code] = true;
                    }
                }
            }

            return $covered;
        }

        $segments = intdiv($u16($best + 6), 2);
        $ends = $best + 14;
        $starts = $ends + 2 * $segments + 2;
        $deltas = $starts + 2 * $segments;
        $rangeOffsets = $deltas + 2 * $segments;

        for ($s = 0; $s < $segments; $s++) {
            $end = $u16($ends + 2 * $s);
            $start = $u16($starts + 2 * $s);
            $delta = $u16($deltas + 2 * $s);
            $rangeOffset = $u16($rangeOffsets + 2 * $s);

            for ($code = $start; $code <= $end && $code !== 0xFFFF; $code++) {
                if ($rangeOffset === 0) {
                    $glyph = ($code + $delta) & 0xFFFF;
                } else {
                    $glyph = $u16($rangeOffsets + 2 * $s + $rangeOffset + 2 * ($code - $start));
                    $glyph = $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
                }

                if ($glyph !== 0) {
                    $covered[$code] = true;
                }
            }
        }

        return $covered;
    }
}
