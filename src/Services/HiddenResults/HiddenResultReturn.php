<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where an action on a waiting result goes back to (docs/features/hidden-results.md §17): the page it was started
 * from - `?return=` validated by ReturnUrl (the puzzle page's "My attempts" row sends it) - else the "Hidden for now"
 * block on the own profile.
 *
 * Right after saving, the apps show the profile under an address with a mark (NativePathConfiguration::AFTER_FORM). An
 * action there goes back to that very address: for the app another one is another screen, white until its page is there.
 */
final readonly class HiddenResultReturn
{
    /** Sent by the forms of a marked profile (hidden_results/_actions.html.twig) */
    private const string FROM_MARKED_PROFILE = 'from_marked_profile';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private PlatformDetector $platformDetector,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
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
            ?? $this->markedProfile($request)
            ?? $this->urlGenerator->generate('my_profile', ['_fragment' => 'hidden-results']);
    }

    private function markedProfile(Request $request): null|string
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        return $playerId !== null && $request->request->has(self::FROM_MARKED_PROFILE) && $this->platformDetector->isNativeApp()
            ? $this->urlGenerator->generate('player_profile', ['playerId' => $playerId, ...NativePathConfiguration::AFTER_FORM, '_fragment' => 'hidden-results'])
            : null;
    }

    public function redirect(Request $request): RedirectResponse
    {
        return new RedirectResponse($this->back($request), Response::HTTP_SEE_OTHER);
    }
}
