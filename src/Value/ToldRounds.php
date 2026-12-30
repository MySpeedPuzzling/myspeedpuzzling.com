<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * The rounds a page said somebody gives back when they take over another name (Component\RoundsGivenBack), as its form
 * sends them back
 */
final class ToldRounds
{
    public const string FIELD = 'told_rounds';

    /**
     * @return null|list<string> null = the page said nothing of rounds: one from before, or not a page of ours
     */
    public static function fromRequest(Request $request): null|array
    {
        if ($request->request->has(self::FIELD) === false) {
            return null;
        }

        return array_values(array_filter(explode(',', $request->request->getString(self::FIELD)), static fn (string $roundId): bool => $roundId !== ''));
    }
}
