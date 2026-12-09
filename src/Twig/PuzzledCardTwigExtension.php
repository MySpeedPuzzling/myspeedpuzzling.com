<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_card_urls(owner, recap)`: the signed URLs of the owner's own Puzzled cards in the page's language
 * ({style, story, og, styles: {<style>: {story, og}}} - the default style's pair at the top, PuzzledCardUrls). Null without a recap, and null unless the owner IS the signed-in viewer - an admin's
 * `?as=` preview never gets a signed URL of somebody else's card, whatever the template passes:
 * `{{ include('puzzled/_share_buttons.html.twig', {cardUrls: puzzled_card_urls(owner, recap), isAdminPreview: isAdminPreview}) }}`.
 */
final class PuzzledCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledCardUrls $puzzledCardUrls,
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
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
    public function cardUrls(PlayerProfile $owner, null|YearRecap $recap): null|array
    {
        if ($recap === null || $recap->playerId !== $owner->playerId) {
            return null;
        }

        if ($this->retrieveLoggedUserProfile->getProfile()?->playerId !== $owner->playerId) {
            return null;
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';

        return $this->puzzledCardUrls->forOwner($recap, $owner, $locale);
    }
}
