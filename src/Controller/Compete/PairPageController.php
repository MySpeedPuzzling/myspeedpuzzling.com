<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlinePairingCodeNotUsable;
use SpeedPuzzling\Web\Message\RedeemOnlinePairingCode;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The pairing page (docs/features/online-competitions/venue.md §4): a second device types the code the first one shows
 * (or arrives from its QR code, which carries it after `#` - assets/controllers/online_pair_controller.js puts it in the
 * field) and is sent to the participant's personal link as the Done-button device (`#paired` - the page reads it and
 * forgets it, compete_flow.js). For guests too - no account, no session, no cookie.
 *
 * A code that opens nothing - unknown, expired, used, or of a link made anew - gets one answer, 422 with the form again.
 * Limits per address (an IPv6 one by its /64 network - one household's or phone's own) and for the whole site count the
 * codes that opened nothing only: a hall of people pairing over one Wi-Fi never fills them, a guess at 887 million codes
 * valid ten minutes gets nowhere at 20 wrong ones in 10 minutes. The form also names the device (`device`, its id on this
 * site) - the server keeps which two devices the code paired (OnlineDevicePairs). The code is never logged: it comes in the body, OnlineTokenRedactor
 * keeps it out of the logs and Sentry, and the database holds its hash only.
 */
final class PairPageController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RateLimiterFactoryInterface $onlinePairIpLimiter,
        private readonly RateLimiterFactoryInterface $onlinePairSiteLimiter,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sparovat',
            'en' => '/en/pair',
            'es' => '/es/pair',
            'ja' => '/ja/pair',
            'fr' => '/fr/pair',
            'de' => '/de/pair',
        ],
        name: 'online_pair_page',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $error = null;

        if ($request->isMethod('POST')) {
            $error = $this->refusal($request);

            if ($error === null) {
                try {
                    $token = $this->messageBus->dispatch(new RedeemOnlinePairingCode(
                        $request->request->getString('code'),
                        OnlineHeartbeat::deviceId($request->request->all()['device'] ?? null),
                    ))
                        ->last(HandledStamp::class)?->getResult();
                    assert(is_string($token));

                    // The device opens the link as the Done button of the pair (the fragment never reaches a server)
                    return self::private(new RedirectResponse($this->generateUrl('compete_page', ['token' => $token]) . '#paired', Response::HTTP_SEE_OTHER));
                } catch (HandlerFailedException $failed) {
                    if (!$failed->getPrevious() instanceof OnlinePairingCodeNotUsable) {
                        throw $failed;
                    }

                    // Only now: a code that worked never counts
                    foreach ($this->limiters($request) as $limiter) {
                        $limiter->consume();
                    }

                    $error = 'online_devices.pair.error.not_usable';
                }
            }
        }

        return self::private($this->render('compete/pair.html.twig', [
            'error' => $error,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
        ], new Response(status: $error === null ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY)));
    }

    /**
     * The page's CSRF token, then the limits - null: go on
     */
    private function refusal(Request $request): null|string
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return 'online_devices.pair.error.expired';
        }

        foreach ($this->limiters($request) as $limiter) {
            // Asks without counting - consume(0) is always accepted, what is left says whether the limit is reached
            if ($limiter->consume(0)->getRemainingTokens() <= 0) {
                return 'online_devices.pair.error.too_many';
            }
        }

        return null;
    }

    /**
     * @return list<LimiterInterface> the address's, the site's
     */
    private function limiters(Request $request): array
    {
        return [
            $this->onlinePairIpLimiter->create(self::network($request->getClientIp())),
            $this->onlinePairSiteLimiter->create('site'),
        ];
    }

    /**
     * An IPv4 address as it is, an IPv6 one as its /64 network: one connection has billions of addresses in it
     */
    public static function network(null|string $ip): string
    {
        return $ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false ? 'unknown' : IpUtils::anonymize($ip, v4Bytes: 0, v6Bytes: 8);
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
