<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use Imagick;
use ImagickDraw;
use ImagickPixel;
use SpeedPuzzling\Web\Results\ResultSocial\ResultStoryFacts;
use SpeedPuzzling\Web\Services\ImageMetadata;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\ResultImageJpeg;
use SpeedPuzzling\Web\Value\PlainNumber;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Draws a result's story card, 1080×1920 (docs/features/home-feed/phase-3-reactions-share.md "The story share card",
 * D-card-look - the proposal's mockup): the photo full bleed, a dark scrim over the lower part with the puzzle, the big
 * time, the pills in the result-badge words and inks, the player; the footer with the hand-made mascot AS IS (scaled
 * only - never redrawn, recoloured or generated), the logo and the site. Only background inside Instagram's bars
 * (SAFE_TOP / SAFE_BOTTOM, the Puzzled values). Texts in the owner's language through PuzzledCardFonts (Rubik, then
 * Noto Sans JP, then Droid - never a tofu box).
 *
 * The text is laid out first, from the bottom up (layout()); the picture gets what is left. A photo is cover-cropped
 * only when it is at least 1080 px wide and not wider than 4:5 (the scrim keeps the text readable on it); anything else
 * (a box image, a small or wide picture) is drawn whole between the top bar and the text (pictureBox() - never under
 * the text), framed with a soft shadow, over a blurred and darkened copy of itself - never upscaled into a blur. No
 * picture: the text block sits in the middle over a dark card with a soft glow of the primary colour.
 */
readonly final class ResultStoryCardRenderer
{
    // Bump when the card is drawn differently - every kept card is drawn again
    public const int VERSION = 4;

    public const int WIDTH = 1080;
    public const int HEIGHT = 1920;
    public const int SAFE_TOP = 250;
    public const int SAFE_BOTTOM = 340;
    // The space between the pieces and the brand (the feed's meta items, at the card's scale)
    private const int META_GAP = 44;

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
     * @param null|string $photo the photo's bytes (null = no picture: a dark card with the text block centred)
     * @param null|string $avatar the player's avatar bytes
     */
    public function render(ResultStoryFacts $facts, string $locale, null|string $photo, null|string $avatar): string
    {
        // The text is laid out first, from the bottom up; the picture gets what is left above it
        $layout = $this->layout($facts, $locale);
        [$card, $drawn] = $this->background($photo, $layout['textTop']);

        if ($drawn === false) {
            $layout = $this->centred($layout);
        }

        $left = self::MARGIN;
        $maxWidth = self::WIDTH - 2 * self::MARGIN;

        $this->footer($card, $layout['footer'], $facts->address ?? ProfileLinkUrl::SITE);
        $this->player($card, $facts, $locale, $left, $layout['player'], $maxWidth, $avatar);
        $this->drawPills($card, $layout['pills'], $left, $layout['pillsTop'], $maxWidth);

        $timeText = $facts->seconds !== null
            ? $this->puzzlingTimeFormatter->shortTime($facts->seconds)
            : $this->trans('share_card.relax', $locale);
        PuzzledCardFonts::annotate($card, $timeText, PuzzledCardFonts::BOLD, 168, '#ffffff', $left - 6, $layout['time']);

        $this->meta($card, $facts, $locale, $left, $layout['meta'], $maxWidth);

        foreach ($layout['nameLines'] as $index => $line) {
            PuzzledCardFonts::annotate($card, $line, PuzzledCardFonts::SEMIBOLD, 62, '#ffffff', $left, $layout['name'] + $index * 74);
        }

        ImageMetadata::strip($card);
        $jpeg = ResultImageJpeg::encode($card);
        $card->clear();

        return $jpeg;
    }

    /**
     * The pieces, then the brand after a wide gap - never a " · " between them (Jan 2026-12-09, the feed's rule). The
     * pieces always whole; a brand too long for the rest of the line ends in "…"
     */
    private function meta(Imagick $card, ResultStoryFacts $facts, string $locale, float $left, float $baseline, float $maxWidth): void
    {
        $color = 'rgba(255,255,255,0.9)';
        $pieces = $this->trans('share_card.pieces', $locale, ['%count%' => PlainNumber::format($facts->piecesCount, $locale)]);
        PuzzledCardFonts::annotate($card, $pieces, PuzzledCardFonts::REGULAR, 38, $color, $left, $baseline);

        if ($facts->brandName === '') {
            return;
        }

        $offset = PuzzledCardFonts::width($pieces, PuzzledCardFonts::REGULAR, 38) + self::META_GAP;
        $brand = PuzzledCardFonts::ellipsize($facts->brandName, PuzzledCardFonts::REGULAR, 38, $maxWidth - $offset);

        if ($brand !== '' && $brand !== '…') {
            PuzzledCardFonts::annotate($card, $brand, PuzzledCardFonts::REGULAR, 38, $color, $left + $offset, $baseline);
        }
    }

    /**
     * Where the text goes, from the bottom up: the footer inside Instagram's bottom bar, the player, the pills, the time,
     * the puzzle's pieces and brand and its name (two lines at most). `textTop` = the top of the name's first line, with
     * room for its ascenders - nothing of the picture may reach below it.
     *
     * @return array{footer: int, player: int, pillsTop: int, time: int, meta: int, name: int, nameLines: list<string>, pills: list<array{string, string}>, textTop: int, blockBottom: int}
     */
    public function layout(ResultStoryFacts $facts, string $locale): array
    {
        $maxWidth = self::WIDTH - 2 * self::MARGIN;
        $footer = self::HEIGHT - self::SAFE_BOTTOM - 24;
        $player = $footer - 150;
        $pills = $this->pills($facts, $locale);
        $pillsTop = $player - 82 - 74;
        $time = $pills === [] ? $player - 110 : $pillsTop - 34;
        $meta = $time - 190;
        $nameLines = PuzzledCardFonts::wrap($facts->puzzleName, PuzzledCardFonts::SEMIBOLD, 62, $maxWidth, 2);
        $name = $meta - 64 - (count($nameLines) - 1) * 74;

        return [
            'footer' => $footer,
            'player' => $player,
            'pillsTop' => $pillsTop,
            'time' => $time,
            'meta' => $meta,
            'name' => $name,
            'nameLines' => $nameLines,
            'pills' => $pills,
            'textTop' => $name - 62 - 48,
            'blockBottom' => $player + ($facts->withNames !== [] ? 40 : 20),
        ];
    }

    /**
     * Where a contained picture (a box image, a small or wide photo) is drawn: whole, never upscaled, centred in the
     * space between Instagram's top bar and the text - its bottom always 40 px above `textTop`
     *
     * @return array{x: int, y: int, width: int, height: int}
     */
    public function pictureBox(int $width, int $height, int $textTop): array
    {
        $top = self::SAFE_TOP + 30;
        $boxWidth = self::WIDTH - 2 * self::MARGIN;
        $boxHeight = max(1, $textTop - 40 - $top);
        $scale = min($boxWidth / max(1, $width), $boxHeight / max(1, $height), 1.0);
        $drawWidth = max(1, (int) floor($width * $scale));
        $drawHeight = max(1, (int) floor($height * $scale));

        return [
            'x' => (int) ((self::WIDTH - $drawWidth) / 2),
            'y' => $top + (int) (($boxHeight - $drawHeight) / 2),
            'width' => $drawWidth,
            'height' => $drawHeight,
        ];
    }

    /**
     * No picture: the text block (puzzle to player) moves to the middle of the space between the top bar and the
     * footer, so the card's top half is never an empty dark field; the footer stays at the bottom
     *
     * @param array{footer: int, player: int, pillsTop: int, time: int, meta: int, name: int, nameLines: list<string>, pills: list<array{string, string}>, textTop: int, blockBottom: int} $layout
     * @return array{footer: int, player: int, pillsTop: int, time: int, meta: int, name: int, nameLines: list<string>, pills: list<array{string, string}>, textTop: int, blockBottom: int}
     */
    private function centred(array $layout): array
    {
        $regionTop = self::SAFE_TOP + 40;
        $regionBottom = $layout['footer'] - 100 - 60;
        $blockHeight = $layout['blockBottom'] - $layout['textTop'];
        $offset = min(0, $regionTop + (int) (($regionBottom - $regionTop - $blockHeight) / 2) - $layout['textTop']);

        foreach (['player', 'pillsTop', 'time', 'meta', 'name', 'textTop', 'blockBottom'] as $key) {
            $layout[$key] += $offset;
        }

        return $layout;
    }

    /**
     * @return array{Imagick, bool} the card with its background, and whether a picture was drawn
     */
    private function background(null|string $photo, int $textTop): array
    {
        $card = new Imagick();
        $card->newImage(self::WIDTH, self::HEIGHT, new ImagickPixel('#1b1f24'));
        $card->setImageFormat('png');

        $picture = null;

        if ($photo !== null) {
            $picture = new Imagick();

            try {
                $picture->readImageBlob($photo);
            } catch (\ImagickException) {
                $picture->clear();
                $picture = null;
            }
        }

        if ($picture === null) {
            // The brand's primary as a soft glow from the top - only colour, nothing drawn or generated
            $glow = new Imagick();
            $glow->newPseudoImage(self::WIDTH, (int) (self::HEIGHT * 0.7), 'gradient:rgba(254,105,106,0.14)-rgba(254,105,106,0)');
            $card->compositeImage($glow, Imagick::COMPOSITE_OVER, 0, 0);
            $glow->clear();

            return [$card, false];
        }

        $picture->autoOrient();
        $picture->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $width = $picture->getImageWidth();
        $height = $picture->getImageHeight();

        if ($width >= self::WIDTH && $height > 0 && $width / $height <= 4 / 5) {
            $picture->cropThumbnailImage(self::WIDTH, self::HEIGHT);
            $card->compositeImage($picture, Imagick::COMPOSITE_OVER, 0, 0);
            $picture->clear();
            $this->scrim($card, $textTop);

            return [$card, true];
        }

        // The whole picture over a blurred, darkened copy of itself - never upscaled into a blur. The scrim darkens the
        // blurred copy only: the sharp picture stays as it is, above the text
        $blurred = clone $picture;
        $blurred->cropThumbnailImage(self::WIDTH / 4, self::HEIGHT / 4);
        $blurred->blurImage(0, 6);
        $blurred->resizeImage(self::WIDTH, self::HEIGHT, Imagick::FILTER_LANCZOS, 1);
        $blurred->modulateImage(55, 80, 100);
        $card->compositeImage($blurred, Imagick::COMPOSITE_OVER, 0, 0);
        $blurred->clear();
        $this->scrim($card, $textTop);

        $box = $this->pictureBox($width, $height, $textTop);
        $picture->resizeImage($box['width'], $box['height'], Imagick::FILTER_LANCZOS, 1);

        $shadow = clone $picture;
        $shadow->setImageBackgroundColor(new ImagickPixel('black'));
        $shadow->shadowImage(70, 24, 0, 0);
        $card->compositeImage($shadow, Imagick::COMPOSITE_OVER, $box['x'] - 48, $box['y'] - 40);
        $shadow->clear();

        $card->compositeImage($picture, Imagick::COMPOSITE_OVER, $box['x'], $box['y']);
        $picture->clear();

        return [$card, true];
    }

    /**
     * A dark gradient from ~35 % of the height (at least 480 px above the text) that is already 0.6 black at the text's top and 0.88 at the bottom -
     * white text stays readable (≥ 4.5:1) on a light photo too; plus a soft shade under Instagram's top bar
     */
    private function scrim(Imagick $card, int $textTop): void
    {
        // A long, soft fade (never a visible band): from ~35 % of the height, or higher when the text starts high
        $top = min((int) (self::HEIGHT * 0.35), $textTop - 480);
        $top = max(0, $top);
        $textTop = max($top + 1, $textTop);

        $fade = new Imagick();
        $fade->newPseudoImage(self::WIDTH, $textTop - $top, 'gradient:rgba(0,0,0,0)-rgba(0,0,0,0.6)');
        $card->compositeImage($fade, Imagick::COMPOSITE_OVER, 0, $top);
        $fade->clear();

        $under = new Imagick();
        $under->newPseudoImage(self::WIDTH, self::HEIGHT - $textTop, 'gradient:rgba(0,0,0,0.6)-rgba(0,0,0,0.88)');
        $card->compositeImage($under, Imagick::COMPOSITE_OVER, 0, $textTop);
        $under->clear();

        // The top bar: a soft shade so the photo's bright sky never meets Instagram's own bar
        $shade = new Imagick();
        $shade->newPseudoImage(self::WIDTH, self::SAFE_TOP, 'gradient:rgba(0,0,0,0.35)-rgba(0,0,0,0)');
        $card->compositeImage($shade, Imagick::COMPOSITE_OVER, 0, 0);
        $shade->clear();
    }

    private function footer(Imagick $card, int $baseline, string $address): void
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
        PuzzledCardFonts::annotate($card, $address, PuzzledCardFonts::REGULAR, 30, 'rgba(255,255,255,0.8)', $logoX + $logoWidth + 16, $baseline + 8);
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

        return $this->trans('share_card.rank', $locale, ['%rank%' => $place, '%total%' => PlainNumber::format($total, $locale)]);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        return html_entity_decode(strip_tags($this->translator->trans($key, $parameters, null, $locale)), ENT_QUOTES | ENT_HTML5);
    }
}
