<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The three looks of our own icons (OwnIcons, docs/design-system/icons.md). They differ only in the classes on the
 * `<i>`: the drawing inside is the same, so a script switches a choice on and off by toggling `own-icon--on`.
 */
enum OwnIconLook: string
{
    /** Something you can choose or open: soft coral filling, dark line. */
    case Off = 'off';

    /** Chosen, or yours: solid red, white lines inside. */
    case On = 'on';

    /** Only tells you something: a plain line. */
    case Line = 'line';

    public function cssClasses(): string
    {
        return match ($this) {
            self::Off => 'own-icon own-icon--soft',
            self::On => 'own-icon own-icon--soft own-icon--on',
            self::Line => 'own-icon',
        };
    }
}
