<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Services\ImageMetadata;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\ResultImageJpeg;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Draws a result's story card, 1080×1920 (docs/features/home-feed/phase-3-reactions-share.md "The story share card",
 * D-card-look - the proposal's mockup): the photo full bleed, a dark scrim over the lower part with the puzzle, the big
 * time, the pills in the result-badge words and inks, the player; the footer with the hand-made mascot AS IS (scaled
 * only - never redrawn, recoloured or generated), the logo and the site. Only background inside Instagram's bars
 * (SAFE_TOP / SAFE_BOTTOM, the Puzzled values). Texts in the owner's language through PuzzledCardFonts (Rubik, then
 * Noto Sans JP, then Droid - never a tofu box).
 *
 * A photo is cover-cropped only when it is at least 1080 px wide and not wider than 4:5; anything else (a box image,
 * a small or wide picture) is drawn whole, framed with a soft shadow, over a blurred and darkened copy of itself -
 * never upscaled into a blur.
 */
readonly final class ResultStoryCardRenderer
{
    // Bump when the card is drawn differently - every kept card is drawn again
    public const int VERSION = 1;

    public const int WIDTH = 1080;
    public const int HEIGHT = 1920;
    public const int SAFE_TOP = 250;
    public const int SAFE_BOTTOM = 340;

    private const int MARGIN = 72;
    private const string MASCOT = __DIR__ . '/../../../public/img/puzzlie-1.png';
    private const string LOGO = __DIR__ . '/../../../public/img/speedpuzzling-logo.png';

    // The result-badge inks (docs/features/result-badges.md): 1st try, Unboxed; Personal best and the rank in white
    private const string INK_FIRST_TRY = '#0f65bd';
    private const string INK_UNBOXED = '#aa4d0e';
    private const string INK_DEFAULT = '#212529';

    public function __construct(
        private TranslatorInterface $translator,
        private PuzzlingTimeFormatter $puzzlingTimeFormatter,
    ) {
    }

    /**
     * @param null|string $photo the photo's bytes (null = no picture: a plain dark card)
     * @param null|string $avatar the player's avatar bytes
     */
    public function render(ResultStoryFacts $facts, string $locale, null|string $photo, null|string $avatar): string
    {
        $card = $this->background($photo);
        $this->scrim($card);

        $left = self::MARGIN;
        $maxWidth = self::WIDTH - 2 * self::MARGIN;
        $bottomLimit = self::HEIGHT - self::SAFE_BOTTOM;

        // From the bottom up: the footer, the player, the pills, the time, the puzzle
        $footerBaseline = $bottomLimit - 24;
        $this->footer($card, $footerBaseline);

        $playerBaseline = $footerBaseline - 150;
        $this->player($card, $facts, $locale, $left, $playerBaseline, $maxWidth, $avatar);

        $pills = $this->pills($facts, $locale);
        $pillsTop = $playerBaseline - 82 - 74;
        $this->drawPills($card, $pills, $left, $pillsTop, $maxWidth);

        $timeBaseline = $pills === [] ? $playerBaseline - 110 : $pillsTop - 34;
        $timeText = $facts->seconds !== null
            ? $this->puzzlingTimeFormatter->shortTime($facts->seconds)
            : $this->trans('share_card.relax', $locale);
        PuzzledCardFonts::annotate($card, $timeText, PuzzledCardFonts::BOLD, 168, '#ffffff', $left - 6, $timeBaseline);

        $metaBaseline = $timeBaseline - 190;
        $meta = trim($this->trans('share_card.pieces', $locale, ['%count%' => number_format($facts->piecesCount, 0, '', ' ')]) . ($facts->brandName !== '' ? ' · ' . $facts->brandName : ''));
        PuzzledCardFonts::annotate($card, PuzzledCardFonts::ellipsize($meta, PuzzledCardFonts::REGULAR, 38, $maxWidth), PuzzledCardFonts::REGULAR, 38, 'rgba(255,255,255,0.86)', $left, $metaBaseline);

        $nameLines = PuzzledCardFonts::wrap($facts->puzzleName, PuzzledCardFonts::SEMIBOLD, 62, $maxWidth, 2);
        $nameBaseline = $metaBaseline - 64 - (count($nameLines) - 1) * 74;

        foreach ($nameLines as $index => $line) {
            PuzzledCardFonts::annotate($card, $line, PuzzledCardFonts::SEMIBOLD, 62, '#ffffff', $left, $nameBaseline + $index * 74);
        }

        ImageMetadata::strip($card);
        $jpeg = ResultImageJpeg::encode($card);
        $card->clear();

        return $jpeg;
    }

    private function background(null|string $photo): Imagick
    {
        $card = new Imagick();
        $card->newImage(self::WIDTH, self::HEIGHT, new ImagickPixel('#1b1f24'));
        $card->setImageFormat('png');

        if ($photo === null) {
            return $card;
        }

        $picture = new Imagick();

        try {
            $picture->readImageBlob($photo);
        } catch (\ImagickException) {
            return $card;
        }

        $picture->autoOrientImage();
        $picture->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $width = $picture->getImageWidth();
        $height = $picture->getImageHeight();

        if ($width >= self::WIDTH && $height > 0 && $width / $height <= 4 / 5) {
            $picture->cropThumbnailImage(self::WIDTH, self::HEIGHT);
            $card->compositeImage($picture, Imagick::COMPOSITE_OVER, 0, 0);
            $picture->clear();

            return $card;
        }

        // The whole picture over a blurred, darkened copy of itself - never upscaled into a blur
        $blurred = clone $picture;
        $blurred->cropThumbnailImage(self::WIDTH / 4, self::HEIGHT / 4);
        $blurred->blurImage(0, 6);
        $blurred->resizeImage(self::WIDTH, self::HEIGHT, Imagick::FILTER_LANCZOS, 1);
        $blurred->modulateImage(55, 80, 100);
        $card->compositeImage($blurred, Imagick::COMPOSITE_OVER, 0, 0);
        $blurred->clear();

        $boxWidth = self::WIDTH - 2 * self::MARGIN;
        $boxHeight = 980;
        $scale = min($boxWidth / $width, $boxHeight / $height, 1.0);
        $drawWidth = max(1, (int) round($width * $scale));
        $drawHeight = max(1, (int) round($height * $scale));
        $picture->resizeImage($drawWidth, $drawHeight, Imagick::FILTER_LANCZOS, 1);

        $x = (int) ((self::WIDTH - $drawWidth) / 2);
        $y = self::SAFE_TOP + 30 + (int) (($boxHeight - $drawHeight) / 2);

        $shadow = clone $picture;
        $shadow->setImageBackgroundColor(new ImagickPixel('black'));
        $shadow->shadowImage(70, 24, 0, 0);
        $card->compositeImage($shadow, Imagick::COMPOSITE_OVER, $x - 48, $y - 40);
        $shadow->clear();

        $card->compositeImage($picture, Imagick::COMPOSITE_OVER, $x, $y);
        $picture->clear();

        return $card;
    }

    /**
     * A dark gradient over the lower ~45 % - white text stays readable (≥ 4.5:1) on any photo
     */
    private function scrim(Imagick $card): void
    {
        $top = (int) (self::HEIGHT * 0.5);
        $gradient = new Imagick();
        $gradient->newPseudoImage(self::WIDTH, self::HEIGHT - $top, 'gradient:rgba(0,0,0,0)-rgba(0,0,0,0.88)');
        $card->compositeImage($gradient, Imagick::COMPOSITE_OVER, 0, $top);
        $gradient->clear();

        // The top bar: a soft shade so the photo's bright sky never meets Instagram's own bar
        $shade = new Imagick();
        $shade->newPseudoImage(self::WIDTH, self::SAFE_TOP, 'gradient:rgba(0,0,0,0.35)-rgba(0,0,0,0)');
        $card->compositeImage($shade, Imagick::COMPOSITE_OVER, 0, 0);
        $shade->clear();
    }

    private function footer(Imagick $card, int $baseline): void
    {
        $mascot = new Imagick(self::MASCOT);
        // Scaled only - the hand-made mascot as it is
        $mascot->resizeImage(0, 112, Imagick::FILTER_LANCZOS, 1);
        $card->compositeImage($mascot, Imagick::COMPOSITE_OVER, self::MARGIN, $baseline - 100);
        $mascotWidth = $mascot->getImageWidth();
        $mascot->clear();

        $logo = new Imagick(self::LOGO);
        $logo->resizeImage(0, 56, Imagick::FILTER_LANCZOS, 1);
        $logoX = self::MARGIN + $mascotWidth + 24;
        $card->compositeImage($logo, Imagick::COMPOSITE_OVER, $logoX, $baseline - 72);
        $logoWidth = $logo->getImageWidth();
        $logo->clear();

        PuzzledCardFonts::annotate($card, 'MySpeedPuzzling', PuzzledCardFonts::BOLD, 36, '#ffffff', $logoX + $logoWidth + 16, $baseline - 30);
        PuzzledCardFonts::annotate($card, 'myspeedpuzzling.com', PuzzledCardFonts::REGULAR, 30, 'rgba(255,255,255,0.8)', $logoX + $logoWidth + 16, $baseline + 8);
    }

    private function player(Imagick $card, ResultStoryFacts $facts, string $locale, int $left, int $baseline, int $maxWidth, null|string $avatar): void
    {
        $size = 84;
        $x = $left;

        if ($avatar !== null) {
            $picture = new Imagick();

            try {
                $picture->readImageBlob($avatar);
                $picture->cropThumbnailImage($size, $size);
                $mask = new Imagick();
                $mask->newImage($size, $size, new ImagickPixel('transparent'));
                $circle = new ImagickDraw();
                $circle->setFillColor(new ImagickPixel('white'));
                $circle->circle($size / 2, $size / 2, $size / 2, 1);
                $mask->drawImage($circle);
                $picture->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);
                $picture->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);
                $card->compositeImage($picture, Imagick::COMPOSITE_OVER, $x, $baseline - $size + 14);
                $mask->clear();
                $x += $size + 24;
            } catch (\ImagickException) {
                // No avatar drawn - the name alone
            }

            $picture->clear();
        }

        $name = $facts->teamName ?? $facts->playerName;
        $nameWidth = $maxWidth - ($x - $left);
        PuzzledCardFonts::annotate($card, PuzzledCardFonts::ellipsize($name, PuzzledCardFonts::SEMIBOLD, 46, $nameWidth), PuzzledCardFonts::SEMIBOLD, 46, '#ffffff', $x, $baseline - ($facts->withNames !== [] ? 20 : 0));

        if ($facts->withNames !== []) {
            $with = $this->trans('share_card.with', $locale, ['%names%' => implode(', ', $facts->withNames)]);
            PuzzledCardFonts::annotate($card, PuzzledCardFonts::ellipsize($with, PuzzledCardFonts::REGULAR, 34, $nameWidth), PuzzledCardFonts::REGULAR, 34, 'rgba(255,255,255,0.82)', $x, $baseline + 26);
        }
    }

    /**
     * @return list<array{string, string}> text, ink
     */
    private function pills(ResultStoryFacts $facts, string $locale): array
    {
        $pills = [];

        if ($facts->firstTry) {
            $pills[] = [$this->trans('first_attempt', $locale), self::INK_FIRST_TRY];
        }

        if ($facts->unboxed) {
            $pills[] = [$this->trans('unboxed', $locale), self::INK_UNBOXED];
        }

        if ($facts->personalBest) {
            $pills[] = [$this->trans('share_card.personal_best', $locale), self::INK_DEFAULT];
        }

        if ($facts->rank !== null && $facts->total !== null) {
            $pills[] = [$this->rankText($facts->rank, $facts->total, $locale), self::INK_DEFAULT];
        }

        return $pills;
    }

    /**
     * @param list<array{string, string}> $pills
     */
    private function drawPills(Imagick $card, array $pills, int $left, int $top, int $maxWidth): void
    {
        $x = $left;
        $height = 64;
        $size = 32;
        $padding = 26;

        foreach ($pills as [$text, $ink]) {
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
            $width = (int) ceil(PuzzledCardFonts::width($text, PuzzledCardFonts::SEMIBOLD, $size)) + 2 * $padding;

            if ($x + $width > $left + $maxWidth) {
                break;
            }

            $pill = new ImagickDraw();
            $pill->setFillColor(new ImagickPixel('#ffffff'));
            $pill->roundRectangle($x, $top, $x + $width, $top + $height, $height / 2, $height / 2);
            $card->drawImage($pill);

            PuzzledCardFonts::annotate($card, $text, PuzzledCardFonts::SEMIBOLD, $size, $ink, $x + $padding, $top + 43);
            $x += $width + 16;
        }
    }

    /**
     * "12th of 214" in each locale's own pattern (share_card.rank, no translated suffix): the place as the locale writes
     * an ordinal - en 12th, cs 12., fr 12e, es 12.º; de "Platz 12", ja "214人中12位" take the plain number
     */
    public function rankText(int $rank, int $total, string $locale): string
    {
        $place = in_array($locale, ['en', 'cs', 'fr', 'es'], true)
            ? (string) (new \NumberFormatter($locale, \NumberFormatter::ORDINAL))->format($rank)
            : (string) $rank;

        return $this->trans('share_card.rank', $locale, ['%rank%' => $place, '%total%' => number_format($total, 0, '', ' ')]);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        return html_entity_decode(strip_tags($this->translator->trans($key, $parameters, null, $locale)), ENT_QUOTES | ENT_HTML5);
    }
}
