<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\Native\NativeWidgetCommunity;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The community numbers of the apps' home-screen widget (docs/features/mobile-apps/widget.md). Public, no sign-in, the
 * same for everybody: shared caches may keep it, a widget asking again gets 304 by its ETag. Not localized, not for
 * search engines (robots.txt disallows /native/).
 */
final class NativeWidgetCommunityController extends AbstractController
{
    public function __construct(
        readonly private NativeWidgetCommunity $widgetCommunity,
    ) {
    }

    #[Route(
        path: '/native/widget/community_v1.json',
        name: 'native_widget_community',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $payload = $this->widgetCommunity->payload();
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $response = new Response();
        $response->headers->set('Content-Type', 'application/json');
        $response->setPublic();
        $response->setMaxAge(NativeWidgetCommunity::CACHE_SECONDS);
        $response->setSharedMaxAge(NativeWidgetCommunity::CACHE_SECONDS);
        // Without generatedAt: a widget asking after the next snapshot gets 304 when nothing it shows changed
        $response->setEtag(NativeWidgetCommunity::etag($payload));
        $response->headers->set('X-Robots-Tag', 'noindex');
        // Same content for every visitor: keep the session listener from making it private
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        if ($response->isNotModified($request)) {
            return $response;
        }

        $response->setContent($body);

        return $response;
    }
}
