<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The QR code of an online venue's address as a file for a printed label (docs/features/online-competitions/venue.md §3) -
 * a PNG of SIZE pixels (10 cm at 300 dpi) and an SVG that prints sharp at any size. Error correction Q: a label on a box
 * gets scratched. The white margin is part of the code (4 modules), so nothing printed beside it spoils it.
 */
final readonly class OnlineVenueQrFile
{
    public const int SIZE = 1200;
    private const int MARGIN = 4;

    public function png(string $address): string
    {
        return new Writer(new GDLibRenderer(self::SIZE, self::MARGIN, 'png'))->writeString($address, 'UTF-8', ErrorCorrectionLevel::Q());
    }

    public function svg(string $address): string
    {
        $renderer = new ImageRenderer(new RendererStyle(self::SIZE, self::MARGIN), new SvgImageBackEnd());

        return new Writer($renderer)->writeString($address, 'UTF-8', ErrorCorrectionLevel::Q());
    }
}
