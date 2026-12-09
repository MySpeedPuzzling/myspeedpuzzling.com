<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_card_urls(owner, recap, preview = false)`: the signed URLs of the owner's own Puzzled cards in the page's
 * language ({style, story, og, styles: {<style>: {story, og}}} - the default style's pair at the top, PuzzledCardUrls).
 * Null without a recap, and null unless the owner IS the signed-in viewer - or, with `preview`, the viewer is an admin
 * (the `?as=` preview's read-only share step: the card and the style chips, never a share button; the card controller
 * serves them to an admin's session, PuzzledFeature::isCardServedTo()):
 * `{{ include('puzzled/_share_buttons.html.twig', {cardUrls: puzzled_card_urls(owner, recap), isAdminPreview: isAdminPreview}) }}`.
 */
final class PuzzledCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledCardUrls $puzzledCardUrls,
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_card_urls', $this->cardUrls(...)),
        ];
    }

    /**
     * @return null|array{style: string, story: string, og: string, styles: array<string, array{story: string, og: string}>, year: int, about: array{line: string, numbers: string}}
     */
    public function cardUrls(PlayerProfile $owner, null|YearRecap $recap, bool $preview = false): null|array
    {
        if ($recap === null || $recap->playerId !== $owner->playerId) {
            return null;
        }

        $isOwner = $this->retrieveLoggedUserProfile->getProfile()?->playerId === $owner->playerId;

        if ($isOwner === false && ($preview === false || $this->puzzledFeature->isAdmin() === false)) {
            return null;
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';

        return $this->puzzledCardUrls->forOwner($recap, $owner, $locale);
    }
}
