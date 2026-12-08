<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `puzzled_card_urls(owner, recap)`: the signed URLs of the owner's own Puzzled cards in the page's language
 * ({story, og}, PuzzledCardUrls), null without a recap. For the owner's own story only - the share slide passes null
 * for an admin's `?as=` preview: `{{ include('puzzled/_share_buttons.html.twig', {cardUrls: isAdminPreview ? null :
 * puzzled_card_urls(owner, recap), isAdminPreview: isAdminPreview}) }}`.
 */
final class PuzzledCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzledCardUrls $puzzledCardUrls,
        readonly private RequestStack $requestStack,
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
     * @return null|array{story: string, og: string}
     */
    public function cardUrls(PlayerProfile $owner, null|YearRecap $recap): null|array
    {
        if ($recap === null) {
            return null;
        }

        $locale = $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';

        return $this->puzzledCardUrls->forOwner($recap, $owner, $locale);
    }
}
