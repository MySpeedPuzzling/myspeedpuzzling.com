<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ProfileLink;

use Imagick;
use ImagickDraw;
use ImagickException;
use ImagickPixel;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardFonts;

/**
 * Draws the 1200×630 preview card of a profile link (docs/features/profile-link.md): avatar with the flag, name, the
 * address, up to three facts. Everything sits in the middle SAFE_WIDTH, so a chat app that crops the picture to a square
 * cuts nothing off. The background and the flags are ready-made files (assets/profile-card), drawn ahead: the backdrop
 * is "Navy glow" of the Puzzled cards (PuzzledCardBackdrop), and ImageMagick's own SVG reader gets some flags wrong.
 */
final class ProfileCardRenderer
{
    /** Bump when the card is drawn differently - every card is then drawn again */
    public const int DRAWING = 1;

    public const int WIDTH = 1200;
    public const int HEIGHT = 630;
    public const int SAFE_WIDTH = 590;

    private const string ASSETS = __DIR__ . '/../../../assets/profile-card';
    // Public: the apps' own bars load them too (native/_face_address.html.twig)
    private const string FLAGS = __DIR__ . '/../../../public/img/flags';
    private const string LOGO = __DIR__ . '/../../../public/img/speedpuzzling-logo.png';
    private const float CENTER = self::WIDTH / 2;
    private const int AVATAR = 236;
    private const int RING = 252;
    private const int FACTS_GAP = 52;
    private const string WHITE = '#ffffff';
    private const string OUTLINE_COLOUR = '#1a2150';
    /** The outline of a text, as a share of its size */
    private const float OUTLINE = 0.06;
    private const string MUTED = 'rgba(255,255,255,0.9)';

    /**
     * @param null|string $avatar the picture's bytes; null or unreadable: the first letter of the name
     * @param list<array{string, string}> $facts figure and label, at most three
     * @param null|string $line in place of the facts ("Just started puzzling")
     */
    public function draw(string $name, string $address, string $code, null|string $country, null|string $avatar, array $facts, null|string $line): string
    {
        $card = $this->background();
        $this->drawAvatar($card, $name, $avatar, 34);
        $this->drawFlag($card, $country, 34);
        $this->drawName($card, $name, 297);
        $this->drawAddress($card, $address, $code);

        if ($facts !== []) {
            $this->drawFacts($card, $facts);
        } elseif ($line !== null) {
            $this->outlined($card, $line, PuzzledCardFonts::SEMIBOLD, 38, 505);
        }

        return $this->jpeg($card);
    }

    /**
     * A private player's card: nothing about them
     */
    public function drawPrivate(string $title, string $line): string
    {
        $card = $this->background();
        $this->shadowed($card, $this->disc(self::RING, self::WHITE), self::CENTER - self::RING / 2, 92, 14, 10);
        $logo = new Imagick(self::LOGO);
        $logo->resizeImage(168, 0, Imagick::FILTER_LANCZOS, 1);
        $card->compositeImage($logo, Imagick::COMPOSITE_OVER, (int) self::CENTER - 84, 144);
        $this->drawName($card, $title, 355);
        $this->outlined($card, $line, PuzzledCardFonts::MEDIUM, 32, 458, self::MUTED);

        return $this->jpeg($card);
    }

    private function background(): Imagick
    {
        $card = new Imagick(self::ASSETS . '/background.jpg');
        $card->setImageFormat('png');

        return $card;
    }

    private function drawAvatar(Imagick $card, string $name, null|string $avatar, int $top): void
    {
        $this->shadowed($card, $this->disc(self::RING, self::WHITE), self::CENTER - self::RING / 2, $top, 14, 10);
        $picture = $avatar === null ? null : $this->picture($avatar);
        $left = (int) (self::CENTER - self::AVATAR / 2);

        if ($picture !== null) {
            $card->compositeImage($this->round($picture, self::AVATAR), Imagick::COMPOSITE_OVER, $left, $top + 8);

            return;
        }

        $disc = new Imagick();
        $disc->newPseudoImage(self::AVATAR, self::AVATAR, 'gradient:#fe7a78-#d8436a');
        $card->compositeImage($this->round($disc, self::AVATAR), Imagick::COMPOSITE_OVER, $left, $top + 8);
        $initial = mb_strtoupper(mb_substr(ltrim($name, '# '), 0, 1));
        $this->centered($card, $initial, PuzzledCardFonts::BOLD, 124, $top + self::RING / 2 - 74, self::WHITE);
    }

    private function picture(string $bytes): null|Imagick
    {
        try {
            $picture = new Imagick();
            // A large JPEG is decoded small - enough for twice the drawn size
            $picture->setOption('jpeg:size', sprintf('%1$dx%1$d', 2 * self::AVATAR));
            $picture->readImageBlob($bytes);
            $picture->setIteratorIndex(0);
            $picture = $picture->getImage();
            $picture->autoOrient();
            $picture->setImageBackgroundColor(self::WHITE);

            return $picture;
        } catch (ImagickException) {
            return null;
        }
    }

    private function drawFlag(Imagick $card, null|string $country, int $top): void
    {
        if ($country === null || preg_match('/^[a-z]{2}$/iD', $country) !== 1) {
            return;
        }

        $file = sprintf('%s/%s.png', self::FLAGS, strtolower($country));

        if (is_file($file) === false) {
            return;
        }

        $this->shadowed($card, $this->disc(66, self::WHITE), self::CENTER + 60, $top + self::RING - 70, 6, 3);
        $card->compositeImage($this->round(new Imagick($file), 56), Imagick::COMPOSITE_OVER, (int) self::CENTER + 65, $top + self::RING - 65);
    }

    private function drawName(Imagick $card, string $name, int $top): void
    {
        [$size, $lines] = PuzzledCardFonts::fit($name, PuzzledCardFonts::BLACK, 74, 34, self::SAFE_WIDTH, 1);
        $this->outlined($card, $lines[0] ?? '', PuzzledCardFonts::BLACK, $size, $top + (74 - $size) * 0.55);
    }

    /**
     * Centred light letters with a dark blue outline and a soft shadow of the same blue behind them - every text that
     * stands directly on the glow
     */
    private function outlined(Imagick $card, string $text, string $weight, float $size, float $top, string $ink = self::WHITE, float $middle = self::CENTER): void
    {
        $outline = max(1.5, $size * self::OUTLINE);
        $blur = max(3.0, $size * 0.1);
        $margin = (int) ceil($outline + 3 * $blur);
        $width = PuzzledCardFonts::width($text, $weight, $size);
        $left = (int) round($middle - $width / 2);
        $layerTop = (int) round($top);

        $letters = new Imagick();
        $letters->newImage((int) ceil($width) + 2 * $margin, (int) ceil($size * 1.5) + 2 * $margin, 'none');
        $letters->setImageFormat('png');
        $this->text($letters, $text, $weight, $size, $margin, $margin, self::OUTLINE_COLOUR);

        // The letters moved around a circle: an outline that works for every font of a mixed name
        $backdrop = clone $letters;

        for ($step = 0; $step < 16; $step++) {
            $angle = $step * M_PI / 8;
            $backdrop->compositeImage($letters, Imagick::COMPOSITE_OVER, (int) round($outline * cos($angle)), (int) round($outline * sin($angle)));
        }

        $shadow = clone $backdrop;
        $shadow->blurImage(0, $blur);
        $card->compositeImage($shadow, Imagick::COMPOSITE_OVER, $left - $margin, $layerTop - $margin + (int) round($size * 0.06));
        $card->compositeImage($backdrop, Imagick::COMPOSITE_OVER, $left - $margin, $layerTop - $margin);
        $this->text($card, $text, $weight, $size, $left, $layerTop, $ink);
    }

    private function drawAddress(Imagick $card, string $address, string $code): void
    {
        $size = 30.0;

        do {
            $size -= 1;
            $addressWidth = PuzzledCardFonts::width($address, PuzzledCardFonts::MEDIUM, $size);
            $codeWidth = PuzzledCardFonts::width($code, PuzzledCardFonts::BOLD, $size);
            $width = $addressWidth + $codeWidth + 104;
        } while ($width > self::SAFE_WIDTH && $size > 18);

        $left = self::CENTER - $width / 2;
        $pill = new Imagick();
        $pill->newImage((int) $width, 66, 'none');
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel(self::WHITE));
        $draw->roundRectangle(0, 0, $width - 1, 65, 33, 33);
        $pill->drawImage($draw);
        $this->shadowed($card, $pill, $left, 394, 8, 5);

        $logo = new Imagick(self::LOGO);
        $logo->resizeImage(50, 0, Imagick::FILTER_LANCZOS, 1);
        $card->compositeImage($logo, Imagick::COMPOSITE_OVER, (int) $left + 18, 404);

        $top = 427 - $size * 0.6;
        $this->text($card, $address, PuzzledCardFonts::MEDIUM, $size, $left + 78, $top, '#5d6679');
        $this->text($card, $code, PuzzledCardFonts::BOLD, $size, $left + 78 + $addressWidth, $top, '#d8343f');
    }

    /**
     * @param non-empty-list<array{string, string}> $facts
     */
    private function drawFacts(Imagick $card, array $facts): void
    {
        $figureSize = 56.0;
        $labelSize = 25.0;

        do {
            $figureSize -= 2;
            $labelSize = min($labelSize, max(19.0, $figureSize / 2));
            $widths = array_map(static fn (array $fact): float => max(
                PuzzledCardFonts::width($fact[0], PuzzledCardFonts::EXTRABOLD, $figureSize),
                PuzzledCardFonts::width($fact[1], PuzzledCardFonts::MEDIUM, $labelSize),
            ), $facts);
            $total = array_sum($widths) + self::FACTS_GAP * (count($facts) - 1);
        } while ($total > self::SAFE_WIDTH && $figureSize > 30);

        $left = self::CENTER - $total / 2;

        foreach ($facts as $index => [$figure, $label]) {
            if ($index > 0) {
                $line = new ImagickDraw();
                $line->setFillColor(new ImagickPixel('rgba(255,255,255,0.4)'));
                $line->rectangle($left - self::FACTS_GAP / 2 - 1, 502, $left - self::FACTS_GAP / 2, 578);
                $card->drawImage($line);
            }

            $middle = $left + $widths[$index] / 2;
            $this->outlined($card, $figure, PuzzledCardFonts::EXTRABOLD, $figureSize, 486 + (54 - $figureSize) * 0.6, self::WHITE, $middle);
            $this->outlined($card, $label, PuzzledCardFonts::MEDIUM, $labelSize, 550, self::MUTED, $middle);
            $left += $widths[$index] + self::FACTS_GAP;
        }
    }

    private function centered(Imagick $card, string $text, string $weight, float $size, float $top, string $ink, float $middle = self::CENTER): void
    {
        $this->text($card, $text, $weight, $size, $middle - PuzzledCardFonts::width($text, $weight, $size) / 2, $top, $ink);
    }

    private function text(Imagick $card, string $text, string $weight, float $size, float $left, float $top, string $ink): void
    {
        [$ascent] = PuzzledCardFonts::lineMetrics($weight, $size);
        PuzzledCardFonts::annotate($card, $text, $weight, $size, $ink, $left, $top + $ascent);
    }

    private function disc(int $size, string $colour): Imagick
    {
        $disc = new Imagick();
        $disc->newImage($size, $size, $colour);

        return $this->round($disc, $size);
    }

    private function round(Imagick $picture, int $size): Imagick
    {
        $picture->cropThumbnailImage($size, $size);
        $picture->setImagePage(0, 0, 0, 0);
        $picture->setImageFormat('png');
        $picture->setImageAlphaChannel(Imagick::ALPHACHANNEL_SET);

        // Twice the size and scaled down: a smooth edge
        $mask = new Imagick();
        $mask->newImage(2 * $size, 2 * $size, 'none');
        $draw = new ImagickDraw();
        $draw->setFillColor(new ImagickPixel(self::WHITE));
        $draw->circle($size, $size, $size, 1);
        $mask->drawImage($draw);
        $mask->resizeImage($size, $size, Imagick::FILTER_LANCZOS, 1);
        $picture->compositeImage($mask, Imagick::COMPOSITE_DSTIN, 0, 0);

        return $picture;
    }

    private function shadowed(Imagick $card, Imagick $shape, float $left, float $top, float $blur, int $down): void
    {
        $shadow = clone $shape;
        $shadow->setImageBackgroundColor('#000000');
        $shadow->shadowImage(38, $blur, 0, 0);
        $card->compositeImage($shadow, Imagick::COMPOSITE_OVER, (int) ($left - 2 * $blur), (int) ($top - 2 * $blur + $down));
        $card->compositeImage($shape, Imagick::COMPOSITE_OVER, (int) $left, (int) $top);
    }

    private function jpeg(Imagick $card): string
    {
        $card->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
        // No metadata: an avatar's EXIF never travels
        $card->stripImage();
        $card->setImageFormat('pjpeg');
        $card->setImageCompression(Imagick::COMPRESSION_JPEG);
        $card->setImageCompressionQuality(88);

        return $card->getImageBlob();
    }
}
