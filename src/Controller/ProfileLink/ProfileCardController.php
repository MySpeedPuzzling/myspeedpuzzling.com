<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ProfileLink;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetProfileCardFacts;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ProfileLink\GetProfileCard;
use SpeedPuzzling\Web\Services\ProfileLink\ProfileLinkPreview;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The og:image of a profile (docs/features/profile-link.md), the same for every viewer. An old version in the address
 * answers with the current card - a player who went private is gone from it at once, so it is never publicly cacheable.
 */
final class ProfileCardController extends AbstractController
{
    private const int BROWSER_KEEPS_SECONDS = 3600;

    public function __construct(
        readonly private GetProfileCardFacts $getProfileCardFacts,
        readonly private GetProfileCard $getProfileCard,
        readonly private CardCache $cardCache,
        readonly private RateLimiterFactoryInterface $profileCardLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/profile-card/{playerId}-{cardLocale}-{version}.jpg',
        name: 'profile_card',
        requirements: [
            'playerId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
            'cardLocale' => 'cs|en|es|ja|fr|de',
            'version' => '[0-9a-f]{16}',
        ],
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $playerId, string $cardLocale, string $version): Response
    {
        if ($this->profileCardLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            $this->logger->info('Profile cards were asked for too often - answered 429.', ['ip' => $request->getClientIp()]);

            return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60', 'Cache-Control' => 'private, no-store']);
        }

        $facts = $this->getProfileCardFacts->byPlayerId($playerId);
        $card = $this->getProfileCard->forFacts($facts, $cardLocale);

        $response = new Response($card->content, Response::HTTP_OK, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'X-Robots-Tag' => 'noindex',
        ]);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        if (ProfileLinkPreview::version($facts, $cardLocale) !== $version) {
            $response->headers->set('Cache-Control', 'no-cache, private');

            return $response;
        }

        $response->setPrivate();
        $response->setMaxAge(min(self::BROWSER_KEEPS_SECONDS, $this->cardCache->secondsKeptAfter($card->keptAt)));
        $response->setEtag(hash('xxh128', $card->content));
        $response->isNotModified($request);

        return $response;
    }
}
