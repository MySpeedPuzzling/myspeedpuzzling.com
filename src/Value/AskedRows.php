<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which rows the script of a big list asks for (assets/far_rows.js): ids in the address, comma separated
 */
final class AskedRows
{
    // More than a screen and what comes after it, and still a short address
    public const int MOST_AT_ONCE = 100;

    /**
     * @return null|list<string> null = not a list of ids
     */
    public static function idsOf(Request $request, string $name): null|array
    {
        $asked = $request->query->all()[$name] ?? '';

        if (is_string($asked) === false) {
            return null;
        }

        // Before anything is taken apart: nobody needs a longer one
        if (strlen($asked) > self::MOST_AT_ONCE * 40) {
            return null;
        }

        $ids = $asked === '' ? [] : array_values(array_unique(array_map(strtolower(...), explode(',', $asked))));

        return array_all($ids, static fn (string $id): bool => Uuid::isValid($id)) ? $ids : null;
    }
}
