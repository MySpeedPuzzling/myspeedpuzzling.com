<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ProfileLink;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PreferredLocale;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkUrl;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\LinkPreviewBot;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A player's short link `/@code` (docs/features/profile-link.md): people and search engines are sent to the profile; an
 * app that only fetches the preview of a shared link gets a page of meta tags instead of the whole profile.
 *
 * One address with two answers by User-Agent: no shared cache may ever keep either.
 */
final class ProfileLinkController extends AbstractController
{
    /** Preview fetchers rarely name a language */
    private const string PREVIEW_LOCALE = 'en';

    public function __construct(
        readonly private GetProfileCardFacts $getProfileCardFacts,
        readonly private ProfileLinkPreview $profileLinkPreview,
        readonly private PreferredLocale $preferredLocale,
        readonly private HiddenPlayers $hiddenPlayers,
    ) {
    }

    #[Route(path: '/@{code}', name: 'profile_link', requirements: ['code' => ProfileLinkUrl::CODE_REQUIREMENT], defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true], methods: ['GET'])]
    public function __invoke(Request $request, string $code): Response
    {
        $playerId = $this->getProfileCardFacts->playerIdOfCode($code);

        if (LinkPreviewBot::fetchesPreviewOnly($request->headers->get('User-Agent'))) {
            $facts = $this->getProfileCardFacts->byPlayerId($playerId);

            return $this->neverShared($this->render('profile_link/preview.html.twig', [
                'facts' => $facts,
                'title' => $this->profileLinkPreview->title($facts, self::PREVIEW_LOCALE),
                'description' => $this->profileLinkPreview->description($facts, self::PREVIEW_LOCALE),
                'card_url' => $this->profileLinkPreview->cardUrl($facts, self::PREVIEW_LOCALE),
            ]));
        }

        // The same 404 as an unknown code: the redirect alone would tell a blocked viewer the player exists
        if ($this->hiddenPlayers->isHidden($playerId)) {
            throw new PlayerNotFound();
        }

        // 302, never 301: a code can change hands and browsers keep a permanent redirect
        return $this->neverShared($this->redirectToRoute('player_profile', [
            'playerId' => $playerId,
            '_locale' => $this->preferredLocale->of($request),
        ]));
    }

    private function neverShared(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->setVary(['User-Agent', 'Accept-Language']);

        return $response;
    }
}
