<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventWizard;

use Symfony\Component\HttpFoundation\Request;

/**
 * A step opened by Review's "Edit" (`?from=review`, creation-wizard.md "Back to review") saves and goes straight back to
 * Review, in both wizards. The parameter stays on the step's form; what the page shows for it is in
 * templates/event_wizard/_bar.html.twig.
 */
final class ReviewReturn
{
    public const string PARAMETER = 'from';
    public const string REVIEW = 'review';
    // "All set" names what is missing: the step that adds it goes back there
    public const string DONE = 'done';

    public static function isAsked(Request $request): bool
    {
        return self::asked($request) === self::REVIEW;
    }

    public static function isDoneAsked(Request $request): bool
    {
        return self::asked($request) === self::DONE;
    }

    /**
     * To hand on with the step's own address
     *
     * @return array<string, string>
     */
    public static function parameters(Request $request): array
    {
        $asked = self::asked($request);

        return $asked !== null ? [self::PARAMETER => $asked] : [];
    }

    private static function asked(Request $request): null|string
    {
        $asked = $request->query->all()[self::PARAMETER] ?? null;

        return $asked === self::REVIEW || $asked === self::DONE ? $asked : null;
    }
}
