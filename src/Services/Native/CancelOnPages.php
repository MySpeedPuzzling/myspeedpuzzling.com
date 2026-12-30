<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether a page shows a Cancel that only leads away: `page_shows_cancel()` in form/_end.html.twig. In the apps Back is
 * always at the top, a second one beside Save would be one too many (docs/design-system/forms.md "The end of a form").
 * A window and a form opened in its place (a frame) keep theirs: there it only closes the form, and Back would leave the page.
 */
final readonly class CancelOnPages
{
    /**
     * Leagues and an event's own registration questions stay as they are until after 28 February 2027, like the pages of
     * online events (docs/TODO.md)
     */
    private const string AS_BEFORE = '/^league_|_(registration|pair_or_team)_questions?$/';

    public function __construct(
        private PlatformDetector $platformDetector,
        private OnlineEventPages $onlineEventPages,
        private RequestStack $requestStack,
    ) {
    }

    public function areShown(): bool
    {
        $request = $this->requestStack->getMainRequest();

        return $request === null
            || $this->platformDetector->isWeb()
            || $request->headers->has('Turbo-Frame')
            || $this->staysAsBefore($request);
    }

    private function staysAsBefore(Request $request): bool
    {
        $route = $request->attributes->get('_canonical_route') ?? $request->attributes->get('_route');

        return is_string($route) && ($this->onlineEventPages->staysLight($route) || preg_match(self::AS_BEFORE, $route) === 1);
    }
}
