<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How the code of a missed lookup was entered, when the screen knows it (docs/features/barcode-scanner/scan-misses.md):
 * the browser's camera scanner, the apps' own native scanner, or typed by hand
 * in the add form. Null in the row = not known (a lookup the server makes
 * for the scanner, multiscan's tray, which takes camera and typed codes alike).
 */
enum ScanInput: string
{
    case Camera = 'camera';
    case NativeScanner = 'native';
    case Typed = 'typed';

    public static function fromInput(null|string $value): null|self
    {
        return self::tryFrom((string) $value);
    }
}
