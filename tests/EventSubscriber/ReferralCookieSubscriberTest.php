<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\EventSubscriber\ReferralCookieSubscriber;
use SpeedPuzzling\Web\Message\RecordReferralClick;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ReferralCookie;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ReferralCookieSubscriberTest extends KernelTestCase
{
    private ReferralCookieSubscriber $subscriber;
    private HttpKernelInterface $httpKernel;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $playerRepository = $container->get(PlayerRepository::class);
        $translator = $container->get(TranslatorInterface::class);
        $requestStack = $container->get(RequestStack::class);
        $dispatched = &$this->dispatched;
        $messageBus = new class ($dispatched) implements MessageBusInterface {
            /** @param list<object> $dispatched */
            public function __construct(private array &$dispatched)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return new Envelope($message);
            }
        };

        $this->subscriber = new ReferralCookieSubscriber(
            $playerRepository,
            $translator,
            $requestStack,
            $messageBus,
            $container->get(RetrieveLoggedUserProfile::class),
            new NullLogger(),
            $container->get(ClockInterface::class),
        );
        $this->httpKernel = $this->createMock(HttpKernelInterface::class);
    }

    public function testRedirectsAndSetsCookieOnValidRefCode(): void
    {
        $request = Request::create('/?ref=player1');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/', $response->getTargetUrl());

        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame(ReferralCookie::NAME, $cookies[0]->getName());
        self::assertSame('player1|' . TestClock::now()->getTimestamp(), $cookies[0]->getValue());
        self::assertTrue($cookies[0]->isHttpOnly());
    }

    public function testRedirectStripsRefButKeepsOtherParams(): void
    {
        $request = Request::create('/en/membership?ref=player1&foo=bar');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/en/membership?foo=bar', $response->getTargetUrl());
    }

    public function testNoRedirectWhenPlayerDoesNotExist(): void
    {
        $request = Request::create('/?ref=NONEXISTENT');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    public function testNoRedirectWhenPlayerNotInReferralProgram(): void
    {
        $request = Request::create('/?ref=player3');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    public function testOverwritesExistingCookie(): void
    {
        $request = Request::create('/?ref=player1');
        $request->cookies->set(ReferralCookie::NAME, 'old_code');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);

        $cookies = $response->headers->getCookies();
        self::assertSame('player1|' . TestClock::now()->getTimestamp(), $cookies[0]->getValue());
    }

    public function testNoRedirectWhenNoRefParam(): void
    {
        $request = Request::create('/some-page');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    public function testNoRedirectForSuspendedPlayer(): void
    {
        $request = Request::create('/?ref=player4');
        $event = new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST);

        $this->subscriber->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
    }

    public function testFirstVisitCountsAClick(): void
    {
        $this->visit('/?ref=player1');

        self::assertEquals([new RecordReferralClick(PlayerFixture::PLAYER_REGULAR)], $this->dispatched);
    }

    public function testSameDeviceOpeningTheLinkAgainIsNotCounted(): void
    {
        $this->visit('/?ref=player1', cookie: 'player1');
        $this->visit('/?ref=player1', cookie: 'player1|' . TestClock::now()->modify('-1 day')->getTimestamp());

        self::assertSame([], $this->dispatched);
    }

    public function testDeviceComingFromAnotherAffiliateIsCounted(): void
    {
        $this->visit('/?ref=player1', cookie: 'player4');

        self::assertCount(1, $this->dispatched);
    }

    public function testLinkPreviewFetchersAreNotCounted(): void
    {
        $this->visit('/?ref=player1', userAgent: 'WhatsApp/2.23.20.0 A');
        $this->visit('/?ref=player1', userAgent: 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)');
        $this->visit('/?ref=player1', userAgent: 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)');
        $this->visit('/?ref=player1', userAgent: '');

        self::assertSame([], $this->dispatched);
    }

    public function testInvalidCodeCountsNothing(): void
    {
        $this->visit('/?ref=player3');
        $this->visit('/?ref=NONEXISTENT');

        self::assertSame([], $this->dispatched);
    }

    private function visit(string $uri, null|string $cookie = null, string $userAgent = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'): void
    {
        $request = Request::create($uri, server: ['HTTP_USER_AGENT' => $userAgent]);

        if ($cookie !== null) {
            $request->cookies->set(ReferralCookie::NAME, $cookie);
        }

        $this->subscriber->onKernelRequest(new RequestEvent($this->httpKernel, $request, HttpKernelInterface::MAIN_REQUEST));
    }
}
