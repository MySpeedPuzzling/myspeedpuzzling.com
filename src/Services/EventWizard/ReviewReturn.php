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

    public static function isAsked(Request $request): bool
    {
        return ($request->query->all()[self::PARAMETER] ?? null) === self::REVIEW;
    }

    /**
     * To hand on with the step's own address
     *
     * @return array<string, string>
     */
    public static function parameters(Request $request): array
    {
        return self::isAsked($request) ? [self::PARAMETER => self::REVIEW] : [];
    }
}
