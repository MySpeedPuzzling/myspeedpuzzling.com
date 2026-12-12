<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where an action on a waiting result goes back to (docs/features/hidden-results.md §17): the page it was started
 * from - `?return=` validated by ReturnUrl (the puzzle page's "My attempts" row sends it) - else the "Hidden for now"
 * block on the own profile.
 */
final readonly class HiddenResultReturn
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The validated `?return=` of the request, to carry on into a form's action and a back link; null = none or unsafe.
     */
    public function of(Request $request): null|string
    {
        $return = ReturnUrl::tryFrom($request->query->getString('return'));

        return $return?->path;
    }

    public function back(Request $request): string
    {
        return $this->of($request)
            ?? $this->urlGenerator->generate('my_profile', ['_fragment' => 'hidden-results']);
    }

    public function redirect(Request $request): RedirectResponse
    {
        return new RedirectResponse($this->back($request), Response::HTTP_SEE_OTHER);
    }
}
