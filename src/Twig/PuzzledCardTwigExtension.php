<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetPuzzledPublicPage;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_card_urls(owner, recap, preview = false, publicPage = false)`: the signed URLs of the owner's own Puzzled
 * cards in the page's language ({style, story, og, styles: {<style>: {story, og}}} - the default style's pair at the
 * top, PuzzledCardUrls). Null without a recap, and null unless the owner IS the signed-in viewer - or, with `preview`,
 * the viewer is an admin (the `?as=` preview's read-only share step: the card and the style chips, never a share
 * button) - or, with `publicPage`, the owner's opt-in public page is open to this viewer (asked again here,
 * PuzzledFeature::isPublicPageOpenTo(): the visitor's last slide shows the owner's Story card, the page's og:image is
 * the og card; the card controller serves a signed card to anybody, no session asked):
 * `{{ include('puzzled/_share_buttons.html.twig', {cardUrls: puzzled_card_urls(owner, recap), isAdminPreview: isAdminPreview}) }}`.
 * `puzzled_community_card_urls(year)`: the community's card (nobody's, unsigned) for a guest and a year without a solve
 * yet - the same shape plus `community: true` (the share step then has no public page switch).
 */
final class PuzzledCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledCardUrls $puzzledCardUrls,
        readonly private RequestStack $requestStack,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzledFeature $puzzledFeature,
        readonly private GetPuzzledPublicPage $getPuzzledPublicPage,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzled_card_urls', $this->cardUrls(...)),
            new TwigFunction('puzzled_community_card_urls', $this->communityCardUrls(...)),
        ];
    }

    /**
     * @return null|array{style: string, story: string, og: string, styles: array<string, array{story: string, og: string}>, year: int, about: array{line: string, numbers: string}}
     */
    public function cardUrls(PlayerProfile $owner, null|YearRecap $recap, bool $preview = false, bool $publicPage = false): null|array
    {
        if ($recap === null || $recap->playerId !== $owner->playerId) {
            return null;
        }

        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if (
            $viewerId !== $owner->playerId
            && ($preview === false || $this->puzzledFeature->isAdmin() === false)
            && ($publicPage === false || $this->isPublicPageOpen($owner, $recap->year, $viewerId) === false)
        ) {
            return null;
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';

        return $this->puzzledCardUrls->forOwner($recap, $owner, $locale);
    }

    /**
     * The community's card (a guest, a year without a solve yet): the same unsigned URLs for everybody, in the page's
     * language; null while no snapshot is stored
     *
     * @return null|array{style: string, story: string, og: string, styles: array<string, array{story: string, og: string}>, year: int, about: array{line: string, numbers: string}, community: true}
     */
    public function communityCardUrls(int $year): null|array
    {
        if ($this->puzzledFeature->isCommunityCardServed() === false) {
            return null;
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';

        return $this->puzzledCardUrls->forCommunity($year, $locale);
    }

    private function isPublicPageOpen(PlayerProfile $owner, int $year, null|string $viewerId): bool
    {
        $page = $this->getPuzzledPublicPage->byPlayerId($owner->playerId, $year, $viewerId);

        return $page !== null && $this->puzzledFeature->isPublicPageOpenTo($page);
    }
}
