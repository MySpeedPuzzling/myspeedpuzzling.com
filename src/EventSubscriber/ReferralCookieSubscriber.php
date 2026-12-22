<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\EventSubscriber;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordReferralClick;
use SpeedPuzzling\Web\Message\RememberReferral;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\LinkPreviewBot;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReferralCookie;
use SpeedPuzzling\Web\Value\ReferralSource;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ReferralCookieSubscriber implements EventSubscriberInterface
{
    /** An app's page answers as usual - its cookie joins that answer */
    private const string APP_COOKIE_ATTRIBUTE = '_msp_referral_cookie';

    public function __construct(
        private PlayerRepository $playerRepository,
        private TranslatorInterface $translator,
        private RequestStack $requestStack,
        private MessageBusInterface $messageBus,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 0],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        $refCode = $request->query->get('ref');

        if (!is_string($refCode) || $refCode === '') {
            return;
        }

        try {
            $player = $this->playerRepository->getByCode($refCode);
        } catch (PlayerNotFound) {
            return;
        }

        if (!$player->isInReferralProgram()) {
            return;
        }

        $now = $this->clock->now();
        $visitorId = $this->visitorId();
        $this->countClick($request, $visitorId, $player->id->toString(), $player->code);
        $this->rememberOnAccount($visitorId, $player->code, $now);
        $cookie = ReferralCookie::create($player->code, $now);

        // The apps remember it silently: no message about subscribing, no extra redirect on the way to the page
        if (PlatformDetector::fromRequest($request)->isNativeApp()) {
            $request->attributes->set(self::APP_COOKIE_ATTRIBUTE, $cookie);

            return;
        }

        // Add flash message
        $playerName = PlayerDisplayName::of($player->name, $player->code);

        try {
            $session = $this->requestStack->getSession();

            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add(
                    'success',
                    $this->translator->trans('referral.flash.cookie_set', ['%name%' => $playerName]),
                );
            }
        } catch (\Symfony\Component\HttpFoundation\Exception\SessionNotFoundException) {
            // No session available (e.g. in tests)
        }

        // Redirect to the same URL without ?ref= so the URL is clean
        $query = $request->query->all();
        unset($query['ref']);
        $cleanUrl = $request->getPathInfo();
        if ($query !== []) {
            $cleanUrl .= '?' . http_build_query($query);
        }

        $response = new RedirectResponse($cleanUrl);
        $response->headers->setCookie($cookie);

        $event->setResponse($response);
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $cookie = $event->getRequest()->attributes->get(self::APP_COOKIE_ATTRIBUTE);

        if ($event->isMainRequest() && $cookie instanceof Cookie) {
            $event->getResponse()->headers->setCookie($cookie);
        }
    }

    private function visitorId(): null|string
    {
        try {
            return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        } catch (\Throwable $e) {
            // Who is looking must never break the landing page
            $this->logger->warning('Could not tell who opened a referral link', ['exception' => $e]);

            return null;
        }
    }

    /**
     * Signed in: the account remembers it at once, so it counts in the apps and on every other device too. A guest's
     * cookie is copied when they sign in (ReferralOnLoginSubscriber).
     */
    private function rememberOnAccount(null|string $visitorId, string $code, DateTimeImmutable $now): void
    {
        if ($visitorId === null) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RememberReferral($visitorId, $code, ReferralSource::Link, $now));
        } catch (\Throwable $e) {
            $this->logger->warning('A referral link could not be saved to the account', ['exception' => $e]);
        }
    }

    /**
     * A click counts the moment the cookie gets this affiliate's code (docs/features/referral-program.md, "Link
     * clicks"): the same device opening the same link again - tomorrow too - still holds the code and is not counted.
     * Link-preview fetchers (chat apps keep no cookies) and the affiliate opening their own link are not counted either.
     */
    private function countClick(Request $request, null|string $visitorId, string $affiliatePlayerId, string $affiliateCode): void
    {
        if (!$request->isMethod('GET')) {
            return;
        }

        if (ReferralCookie::fromRequest($request)?->code === $affiliateCode) {
            return;
        }

        if (LinkPreviewBot::matches($request->headers->get('User-Agent'))) {
            return;
        }

        if ($visitorId === $affiliatePlayerId) {
            return;
        }

        try {
            $this->messageBus->dispatch(new RecordReferralClick($affiliatePlayerId));
        } catch (\Throwable $e) {
            // A lost click must never break the landing page
            $this->logger->warning('Could not record a referral link click', ['exception' => $e]);
        }
    }
}
