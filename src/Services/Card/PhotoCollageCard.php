<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Card;

use Imagick;
use ImagickDraw;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ExceptionInterface as ImageException;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Typography\FontFactory;
use Psr\Log\LoggerInterface;
use Sentry\Tracing\SpanContext;
use SpeedPuzzling\Web\Services\ImageMetadata;
use SpeedPuzzling\Web\Services\ResultImageJpeg;
use SpeedPuzzling\Web\Services\ResultImageText;

use function Sentry\trace;

/**
 * The preview card of a gallery or an event's photos (docs/features/galleries.md §5.3), 1200×630 - what a chat app or a
 * social network shows for a shared link (og:image). Left, a collage of up to MAX_PHOTOS photos, cover first (tiles());
 * without any, the MySpeedPuzzling mark on the brand colour. Right, the MySpeedPuzzling logo, the title (two lines at
 * most, then an ellipsis) and the lines under it ("by …", "N photos · M puzzles · P pieces"), each one line.
 *
 * Takes the photos' bytes and the final texts: what to show and in which language is the caller's (GetGalleryCard,
 * GetEventPhotosCard - G1, E1); nothing here depends on who looks. The text is drawn like the result share card's
 * (ResultImageText), the JPEG written like it (ResultImageJpeg), with no metadata (ImageMetadata::strip()).
 */
readonly final class PhotoCollageCard
{
    public const int WIDTH = 1200;
    public const int HEIGHT = 630;
    public const int MAX_PHOTOS = 4;
    public const int TITLE_LINES = 2;

    /** The collage is the left square of the card */
    private const int COLLAGE_SIZE = self::HEIGHT;
    private const int TEXT_X = self::COLLAGE_SIZE + 50;
    public const int TEXT_WIDTH = self::WIDTH - self::TEXT_X - 50;
    private const int LOGO_Y = 50;
    private const int TITLE_Y = 150;
    public const int TITLE_SIZE = 52;
    public const int LINE_SIZE = 30;
    private const float LINE_HEIGHT = 1.25;

    private const string PANEL_COLOR = '#212529';
    private const string PATTERN_COLOR = '#fa726f';

    public const string REGULAR_FONT = __DIR__ . '/../../../assets/fonts/Rubik/Rubik-Regular.ttf';
    public const string LIGHT_FONT = __DIR__ . '/../../../assets/fonts/Rubik/Rubik-Light.ttf';
    /**
     * Rubik has no CJK glyphs and Droid Sans Fallback (the base image's fonts-droid-fallback, web-base-php85) has no
     * Latin ones - not even digits: a text is drawn (and measured) in runs (runs()), its Chinese / Japanese / Korean
     * letters and their punctuation in CJK_FONT, the rest in Rubik. Chosen by the letters, never by the locale - an
     * English-speaking owner can have a Japanese name.
     */
    public const string CJK_FONT = '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf';
    private const string CJK_LETTERS = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\x{3000}-\x{303F}\x{30FB}-\x{30FF}\x{FF01}-\x{FF60}\x{FFE0}-\x{FFEE}]';
    private const string LOGO = __DIR__ . '/../../../public/img/speedpuzzling-logo.png';
    private const string MARK = __DIR__ . '/../../../public/img/speedpuzzling-logo-square.png';

    public function __construct(
        private ImageManager $imageManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $photos the photos' bytes, cover first - the first MAX_PHOTOS that decode are drawn (one that
     *        does not is left out, never fails the card)
     * @param list<string> $lines the lines under the title, each cut to one line
     * @return string the card as a JPEG
     */
    public function draw(array $photos, string $title, array $lines): string
    {
        $image = $this->timed('draw', function () use ($photos, $title, $lines): ImageInterface {
            $image = $this->imageManager->createImage(self::WIDTH, self::HEIGHT)->fill(self::PANEL_COLOR);
            $decoded = $this->decoded($photos);

            if ($decoded === []) {
                $this->drawPattern($image);
            }

            foreach (self::tiles(count($decoded)) as $index => [$x, $y, $width, $height]) {
                $image->insert($decoded[$index]->cover($width, $height), $x, $y);
            }

            $image->insert($this->imageManager->decodePath(self::LOGO)->scaleDown(64, 64), self::TEXT_X, self::LOGO_Y);

            $titleLines = self::fit($title, self::REGULAR_FONT, self::TITLE_SIZE, self::TEXT_WIDTH, self::TITLE_LINES);

            foreach ($titleLines as $index => $titleLine) {
                self::drawLine($image, $titleLine, self::TITLE_Y + (int) ($index * self::TITLE_SIZE * self::LINE_HEIGHT), self::REGULAR_FONT, self::TITLE_SIZE);
            }

            $y = self::TITLE_Y + (int) (count($titleLines) * self::TITLE_SIZE * self::LINE_HEIGHT) + 30;

            foreach ($lines as $line) {
                $fitted = self::fit($line, self::LIGHT_FONT, self::LINE_SIZE, self::TEXT_WIDTH, 1);
                self::drawLine($image, $fitted[0] ?? '', $y, self::LIGHT_FONT, self::LINE_SIZE);
                $y += (int) (self::LINE_SIZE * 1.6);
            }

            return $image;
        });

        // Drawn over the players' photos: nothing of theirs (EXIF, GPS) may reach a public image
        $native = $image->core()->native();
        assert($native instanceof Imagick);
        ImageMetadata::strip($native);

        return $this->timed('encode', static fn (): string => ResultImageJpeg::encode($native));
    }

    /**
     * Where each photo goes in the left square, cover first: 1 → the square; 2 → two halves; 3 → one large and two
     * small; 4 → 2×2. Each photo is cropped to cover its tile.
     *
     * @return list<array{int, int, int, int}> x, y, width, height
     */
    public static function tiles(int $count): array
    {
        $full = self::COLLAGE_SIZE;
        $half = intdiv($full, 2);
        $large = intdiv($full * 2, 3);

        return match (true) {
            $count <= 0 => [],
            $count === 1 => [[0, 0, $full, $full]],
            $count === 2 => [[0, 0, $half, $full], [$half, 0, $full - $half, $full]],
            $count === 3 => [[0, 0, $large, $full], [$large, 0, $full - $large, $half], [$large, $half, $full - $large, $full - $half]],
            default => [[0, 0, $half, $half], [$half, 0, $full - $half, $half], [0, $half, $half, $full - $half], [$half, $half, $full - $half, $full - $half]],
        };
    }

    /**
     * The text broken into lines no wider than $maxWidth, at most $maxLines - the last one then ends with an ellipsis.
     * Breaks between words; a word longer than a line (or a text without spaces) letter by letter.
     *
     * @return list<string>
     */
    public static function fit(string $text, string $fontFile, int $size, int $maxWidth, int $maxLines): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '' || $maxLines < 1) {
            return [];
        }

        $fits = static fn (string $line): bool => self::width($line, $fontFile, $size) <= $maxWidth;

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

        // The last line runs on with what did not fit and is cut letter by letter - cut at a word, "by" followed by a
        // name without spaces would lose all of the name
        $last = implode(' ', array_slice($lines, $maxLines - 1, 2));
        $lines = array_slice($lines, 0, $maxLines - 1);

        while ($last !== '' && $fits(rtrim($last) . '…') === false) {
            $last = mb_substr($last, 0, -1);
        }

        $lines[] = rtrim($last) . '…';

        return $lines;
    }

    /**
     * The text cut into runs of one font each: CJK letters in CJK_FONT, everything else in `$font` (Rubik). Without the
     * CJK file one run in `$font` - the letters stay boxes, never a failed card.
     *
     * @return list<array{string, string}> the run's text and its font file
     */
    public static function runs(string $text, string $font): array
    {
        if ($text === '') {
            return [];
        }

        if (is_file(self::CJK_FONT) === false) {
            return [[$text, $font]];
        }

        $runs = [];

        foreach (preg_split('/(' . self::CJK_LETTERS . '+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $runs[] = [$part, preg_match('/^' . self::CJK_LETTERS . '/u', $part) === 1 ? self::CJK_FONT : $font];
        }

        return $runs;
    }

    /**
     * How wide the text is drawn at $size, each run measured in its own font
     */
    public static function width(string $text, string $font, int $size): float
    {
        $canvas = new Imagick();
        $canvas->newImage(1, 1, 'none');
        $width = 0.0;

        foreach (self::runs($text, $font) as [$run, $file]) {
            $draw = new ImagickDraw();
            $draw->setFont($file);
            $draw->setFontSize($size);
            /** @var array{textWidth: float} $metrics */
            $metrics = $canvas->queryFontMetrics($draw, $run);
            $width += $metrics['textWidth'];
        }

        $canvas->clear();

        return $width;
    }

    /**
     * One line at the left of the text column, its top at $y, run by run - every run on the baseline $font's layout
     * gives the line, so Droid's letters sit on Rubik's line
     */
    private static function drawLine(ImageInterface $image, string $text, int $y, string $font, int $size): void
    {
        $x = (float) self::TEXT_X;

        foreach (self::runs($text, $font) as [$run, $file]) {
            ResultImageText::drawRun($image, $run, $x, $y, self::font($file, $size), self::font($font, $size));
            $x += self::width($run, $file, $size);
        }
    }

    /**
     * @param list<string> $photos
     * @return list<ImageInterface>
     */
    private function decoded(array $photos): array
    {
        $decoded = [];

        foreach ($photos as $index => $bytes) {
            if (count($decoded) >= self::MAX_PHOTOS) {
                break;
            }

            try {
                $decoded[] = $this->imageManager->decodeBinary($bytes);
            } catch (ImageException $exception) {
                // A stored photo that does not decode is a data problem worth a look - the card goes on without it
                $this->logger->warning('A photo of a preview card could not be decoded', [
                    'position' => $index,
                    'exception' => $exception,
                ]);
            }
        }

        return $decoded;
    }

    /**
     * No photo to show: the MySpeedPuzzling mark on the brand colour
     */
    private function drawPattern(ImageInterface $image): void
    {
        $square = $this->imageManager->createImage(self::COLLAGE_SIZE, self::COLLAGE_SIZE)->fill(self::PATTERN_COLOR);
        $square->insert($this->imageManager->decodePath(self::MARK)->scaleDown(300, 300), 0, 0, 'center');
        $image->insert($square, 0, 0);
    }

    /**
     * @return callable(FontFactory): void
     */
    private static function font(string $file, int $size): callable
    {
        return static function (FontFactory $font) use ($file, $size): void {
            $font->filename($file);
            $font->size($size);
            $font->align('left', 'top');
            $font->lineHeight(self::LINE_HEIGHT);
        };
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function timed(string $step, callable $work): mixed
    {
        return trace(
            static fn (): mixed => $work(),
            SpanContext::make()->setOp('gallery_card')->setDescription($step),
        );
    }
}
