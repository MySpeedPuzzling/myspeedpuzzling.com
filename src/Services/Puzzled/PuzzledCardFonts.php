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
    public const string EXTRABOLD = 'extrabold';
    public const string BOLD = 'bold';
    public const string SEMIBOLD = 'semibold';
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

    /** Kinsoku: never at the start of a line (small kana, the long-vowel mark, closing and other trailing punctuation) */
    private const string NO_LINE_START = 'ぁぃぅぇぉっゃゅょゎゕゖァィゥェォッャュョヮヵヶㇰㇱㇲㇳㇴㇵㇶㇷㇸㇹㇺㇻㇼㇽㇾㇿーｰ、。，．,.・：；？！:;?!）〕］｝〉》」』】〙〗〟’”)]}｝ゝゞヽヾ々〻…‥';
    /** Kinsoku: never at the end of a line (opening punctuation) */
    private const string NO_LINE_END = '（〔［｛〈《「『【〘〖〝‘“([{｛';

    /**
     * Short words that stay with the word after them (a no-break space after them, typographically): every word of one
     * or two letters (a, I, v, na, de, mi, un, du, à, on …) and these longer articles, prepositions and conjunctions of
     * the six locales. An elided article goes with its word: d'une, l'année. Nouns of three letters (año, Tag, rok)
     * may end a line.
     */
    private const array GLUE_WORDS = [
        'the', 'and', 'for', 'with', 'from', 'into',
        'une', 'les', 'des', 'aux', 'mon', 'mes', 'ton', 'tes', 'son', 'ses', 'sur', 'par', 'pour', 'dans', 'avec', 'sous', 'ces',
        'del', 'los', 'las', 'una', 'unos', 'unas', 'con', 'por', 'sin', 'para', 'como', 'tus', 'sus',
        'der', 'die', 'das', 'den', 'dem', 'ein', 'eine', 'einen', 'einem', 'einer', 'eines', 'und', 'mit', 'für', 'zum', 'zur', 'vom', 'von', 'van',
        'pro', 'při', 'nad', 'pod', 'před', 'mezi',
        // Possessives go with their noun too: mein Puzzlejahr, můj rok, notre année
        'our', 'your', 'their', 'mein', 'meine', 'dein', 'deine', 'unser', 'unsere', 'můj', 'moje', 'tvůj', 'tvoje', 'náš', 'naše',
        'notre', 'votre', 'nos', 'vos', 'nuestra', 'nuestro', 'nuestras', 'nuestros',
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
            self::EXTRABOLD => [self::FONTS . '/Rubik/Rubik-ExtraBold.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Bold.ttf'],
            self::SEMIBOLD => [self::FONTS . '/Rubik/Rubik-SemiBold.ttf', self::FONTS . '/NotoSansJP/NotoSansJP-Bold.ttf'],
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
     * The text as it is drawn: the separators Rubik lacks swapped, line breaks and runs of spaces folded - except
     * no-break spaces between two digits (a figure's group gap, PuzzledCardRenderer::GROUP_GAP: two of them)
     */
    public static function normalize(string $text): string
    {
        // A run of whitespace is one space, unless it is only no-break spaces with a digit on both sides
        return trim((string) preg_replace_callback(
            '/(\d?)(\s+)(?=(\d?))/u',
            static fn (array $m): string => $m[1] . ($m[1] !== '' && $m[3] !== '' && preg_match('/^\x{00A0}+$/u', $m[2]) === 1 ? $m[2] : ' '),
            strtr($text, self::REPLACEMENTS),
        ));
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

            // Noto Sans JP's heaviest cut here is Bold: next to Rubik Black (the figures: 約40) and Rubik Bold it is
            // thickened by an outline in its own ink, so a Japanese run has the weight of the Latin around it
            $thicken = match ($weight) {
                self::BLACK => 0.045,
                self::EXTRABOLD => 0.032,
                self::BOLD => 0.02,
                default => 0.0,
            };

            if ($thicken > 0 && str_contains($file, 'NotoSansJP-Bold')) {
                $draw->setStrokeColor(new ImagickPixel($color));
                $draw->setStrokeWidth($size * $thicken);
                $draw->setStrokeAntialias(true);
            }

            $image->annotateImage($draw, $x, $baseline, 0, $run);
            /** @var array{textWidth: float} $metrics */
            $metrics = $canvas->queryFontMetrics($draw, $run);
            $x += $metrics['textWidth'];
        }

        $canvas->clear();
    }

    /**
     * The longest start of the text that fits $maxWidth with an ellipsis after it (the whole text when it fits). Cuts
     * at a word boundary (a space or a hyphen) - a person's name is never cut mid-word; only a text with no boundary
     * that fits (one very long word, Japanese without spaces) is cut between letters.
     */
    public static function ellipsize(string $text, string $weight, float $size, float $maxWidth, float $letterSpacing = 0.0): string
    {
        $text = self::normalize($text);

        if (self::width($text, $weight, $size, $letterSpacing) <= $maxWidth) {
            return $text;
        }

        $fits = static fn (string $candidate): bool => self::width($candidate, $weight, $size, $letterSpacing) <= $maxWidth;

        // Words, each with the space or hyphen that ends it
        $words = preg_split('/(?<=[ \-‐])/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];

        while (count($words) > 1) {
            array_pop($words);
            $kept = rtrim(implode('', $words), " ,;:·-‐");

            // Never "…von…" or "Hohenzollern-…": a short word goes with the word that was cut, a hyphen with it too
            if (count($words) > 1 && self::isGlue(rtrim((string) end($words), ' -‐'))) {
                continue;
            }

            $candidate = $kept . '…';

            if ($fits($candidate)) {
                return $candidate;
            }
        }

        $letters = mb_str_split($text);

        while ($letters !== []) {
            array_pop($letters);
            $candidate = rtrim(implode('', $letters)) . '…';

            if ($fits($candidate)) {
                return $candidate;
            }
        }

        return '…';
    }

    /**
     * The text broken into lines no wider than $maxWidth, at most $maxLines - the last one then ends with an ellipsis.
     * Breaks at spaces (and after a hyphen); Japanese and Chinese between characters, following kinsoku: no line starts
     * with small kana, ー or closing punctuation, none ends with opening punctuation. Two lines are balanced - the break
     * that makes them most even, so no word is left alone on the second line - nor one short word alone on the first
     * (then even after a glue word of four letters or more).
     *
     * @return list<string>
     */
    public static function wrap(string $text, string $weight, float $size, float $maxWidth, int $maxLines): array
    {
        $lines = self::lines($text, $weight, $size, $maxWidth);

        if (count($lines) <= $maxLines) {
            return $lines;
        }

        $kept = array_slice($lines, 0, $maxLines - 1);
        $rest = '';

        // The lines rejoined as they were written: no space after a hyphen the line broke at
        foreach (array_slice($lines, $maxLines - 1) as $line) {
            $rest .= ($rest === '' || preg_match('/[\-‐]$/u', $rest) === 1 ? '' : ' ') . $line;
        }

        $kept[] = self::ellipsize($rest, $weight, $size, $maxWidth);

        return $kept;
    }

    /**
     * The largest size from $size down to $minSize at which the text fits in $maxLines lines of $maxWidth, and those
     * lines - wrap() at $minSize (its last line ellipsized) when even that is too long
     *
     * @return array{float, list<string>}
     */
    public static function fit(string $text, string $weight, float $size, float $minSize, float $maxWidth, int $maxLines): array
    {
        for ($try = $size; $try > $minSize; $try -= 2) {
            $lines = self::lines($text, $weight, $try, $maxWidth);

            if (count($lines) <= $maxLines) {
                return [$try, $lines];
            }
        }

        return [$minSize, self::wrap($text, $weight, $minSize, $maxWidth, $maxLines)];
    }

    /**
     * All the lines the text takes (no limit), the break of two lines balanced
     *
     * @return list<string>
     */
    public static function lines(string $text, string $weight, float $size, float $maxWidth): array
    {
        $text = trim(self::normalize($text));

        if ($text === '') {
            return [];
        }

        $fits = static fn (string $line): bool => self::width($line, $weight, $size) <= $maxWidth;
        $characters = mb_str_split($text);
        $count = count($characters);
        // Where a line may end: before $characters[$i] - $breaks as people write (never after a short word), $loose
        // any space or hyphen, used only when no such break fits (a text of short words never breaks mid-word)
        $breaks = [];
        $loose = [];

        for ($i = 1; $i < $count; $i++) {
            if (self::canBreakBefore($characters, $i, strict: true)) {
                $breaks[] = $i;
            } elseif (self::canBreakBefore($characters, $i, strict: false)) {
                $loose[] = $i;
            }
        }

        $any = array_merge($breaks, $loose);
        sort($any);

        $slice = static fn (int $from, int $to): string => trim(implode('', array_slice($characters, $from, $to - $from)));

        // Greedy: the longest start that fits, at an allowed break; a part with no break that fits is cut anywhere
        // kinsoku allows, then anywhere at all
        $lines = [];
        $from = 0;

        while ($from < $count) {
            if ($fits($slice($from, $count))) {
                $lines[] = $slice($from, $count);

                break;
            }

            $to = null;

            foreach ([$breaks, $any] as $allowed) {
                foreach ($allowed as $break) {
                    if ($break > $from && $fits($slice($from, $break))) {
                        $to = $break;
                    }
                }

                if ($to !== null) {
                    break;
                }
            }

            if ($to === null) {
                $to = $from + 1;

                for ($i = $from + 1; $i < $count && $fits($slice($from, $i + 1)); $i++) {
                    $to = $i + 1;
                }

                for ($i = $to; $i > $from + 1; $i--) {
                    if (self::kinsokuAllows($characters, $i)) {
                        $to = $i;

                        break;
                    }
                }
            }

            $line = $slice($from, $to);

            if ($line !== '') {
                $lines[] = $line;
            }

            $from = $to;
        }

        if (count($lines) !== 2) {
            return $lines;
        }

        // Balance two lines: the break where the longer line is shortest - among the breaks as people write, the loose
        // ones only when none of those gives two lines that fit
        foreach ([$breaks, $any] as $allowed) {
            $best = null;
            $bestWidth = INF;

            foreach ($allowed as $break) {
                $first = $slice(0, $break);
                $second = $slice($break, $count);

                if ($first === '' || $second === '' || $fits($first) === false || $fits($second) === false) {
                    continue;
                }

                $width = max(self::width($first, $weight, $size), self::width($second, $weight, $size));

                if ($width < $bestWidth - 0.5) {
                    $best = [$first, $second];
                    $bestWidth = $width;
                }
            }

            if ($best === null) {
                continue;
            }

            // One short word alone on the first line ("Teil | eines Puzzlejahres"): a break after a longer glue word
            // ("Teil eines | Puzzlejahres") when that is clearly more even
            if ($allowed === $breaks && str_contains($best[0], ' ') === false && self::width($best[0], $weight, $size) < 0.5 * $bestWidth) {
                foreach ($loose as $break) {
                    $first = $slice(0, $break);
                    $second = $slice($break, $count);
                    $glue = self::wordBefore($characters, $characters[$break - 1] === ' ' ? $break - 1 : $break);

                    if (mb_strlen($glue) < 4 || $fits($first) === false || $fits($second) === false) {
                        continue;
                    }

                    $width = max(self::width($first, $weight, $size), self::width($second, $weight, $size));

                    if ($width < $bestWidth * 0.85) {
                        $best = [$first, $second];
                        $bestWidth = $width;
                    }
                }
            }

            return $best;
        }

        return $lines;
    }

    /**
     * May a line end before $characters[$i]? Strict: as people write - never right after a short word (isGlue(): "mi |
     * año", "Puzzleur du | week-end", "on | the clock"), never at a hyphen with three letters or fewer on either side
     * (week-|end); otherwise at any space and after any hyphen inside a word
     *
     * @param list<string> $characters
     */
    private static function canBreakBefore(array $characters, int $i, bool $strict = true): bool
    {
        $previous = $characters[$i - 1];
        $next = $characters[$i];

        if ($next === ' ') {
            return false;
        }

        if ($previous === ' ') {
            return $strict === false || self::isGlue(self::wordBefore($characters, $i - 1)) === false;
        }

        // After a hyphen inside a word (Hohenzollern-|Sigmaringen)
        if (($previous === '-' || $previous === '‐') && preg_match('/\pL/u', $next) === 1) {
            if ($strict === false) {
                return true;
            }

            $after = '';

            for ($j = $i; $j < count($characters) && preg_match('/\pL/u', $characters[$j]) === 1; $j++) {
                $after .= $characters[$j];
            }

            return mb_strlen(self::wordBefore($characters, $i - 1)) > 3 && mb_strlen($after) > 3;
        }

        if (self::isCjk($previous) || self::isCjk($next)) {
            return self::kinsokuAllows($characters, $i);
        }

        return false;
    }

    /**
     * The word that ends right before $characters[$end] (since the last space or hyphen), without punctuation
     *
     * @param list<string> $characters
     */
    private static function wordBefore(array $characters, int $end): string
    {
        $word = '';

        for ($j = $end - 1; $j >= 0 && $characters[$j] !== ' ' && $characters[$j] !== '-' && $characters[$j] !== '‐'; $j--) {
            $word = $characters[$j] . $word;
        }

        return $word;
    }

    /**
     * A short word that belongs with the word after it: one or two letters, or one of GLUE_WORDS - an elided article
     * (d', l', qu') counted without its apostrophe: d'une is "une"
     */
    public static function isGlue(string $word): bool
    {
        $word = mb_strtolower((string) preg_replace('/^[^\pL]+|[^\pL]+$/u', '', $word));
        $word = (string) preg_replace("/^(?:[dljmnstc]|qu)['’]/u", '', $word);
        $letters = preg_match_all('/\pL/u', $word);

        // Japanese and Chinese words are not spaced that way (山田 花子 breaks between its characters anyway)
        if ($letters === 0 || $letters === false || preg_match('/[\x{3000}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]/u', $word) === 1) {
            return false;
        }

        return $letters <= 2 || in_array($word, self::GLUE_WORDS, true);
    }

    /**
     * @param list<string> $characters
     */
    private static function kinsokuAllows(array $characters, int $i): bool
    {
        return mb_strpos(self::NO_LINE_START, $characters[$i]) === false
            && mb_strpos(self::NO_LINE_END, $characters[$i - 1]) === false;
    }

    private static function isCjk(string $character): bool
    {
        return preg_match('/[\x{3000}-\x{30FF}\x{3400}-\x{9FFF}\x{F900}-\x{FAFF}\x{FF00}-\x{FFEF}]/u', $character) === 1;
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
