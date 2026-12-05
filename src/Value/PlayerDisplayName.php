<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a player is named on any surface (page, e-mail, push, export): their name, or - a player without one - "#" and
 * their code in capitals, e.g. "#LXTXPK" (Jan 2026-12-05). The code is stored lowercase, URLs and search keep it so;
 * only the text shown to a person goes through here. Twig: `player_display_name(name, code)`.
 *
 * No privacy here: a private player is masked by the caller (PrivateProfileAccess) before a name or code reaches this.
 */
final class PlayerDisplayName
{
    public static function of(null|string $name, string $code): string
    {
        if ($name !== null && trim($name) !== '') {
            return $name;
        }

        return self::code($code);
    }

    /**
     * For rows where the player may be missing (a deleted account, a guest): null when there is neither a name nor a code
     */
    public static function orNull(null|string $name, null|string $code): null|string
    {
        if ($code === null || $code === '') {
            return $name !== null && trim($name) !== '' ? $name : null;
        }

        return self::of($name, $code);
    }

    /**
     * "#LXTXPK" - the code as it is shown next to or instead of a name
     */
    public static function code(string $code): string
    {
        return '#' . strtoupper(ltrim($code, '#'));
    }
}
