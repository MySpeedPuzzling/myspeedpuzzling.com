<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use SpeedPuzzling\Web\EventSubscriber\AnchorAfterFormSubscriber;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * One visitor's requests, one after another, each answered as given; answer() tells the place the answer names
 */
final class FormExchange
{
    public readonly MockClock $clock;

    public readonly Session $session;

    private readonly AnchorAfterFormSubscriber $subscriber;

    public function __construct(bool $hasSession = true)
    {
        $this->clock = new MockClock(TestClock::now());
        $this->session = new Session(new MockArraySessionStorage());
        $this->subscriber = new AnchorAfterFormSubscriber($this->clock);

        if ($hasSession) {
            $this->session->start();
        }
    }

    /**
     * @param array<string, string> $server
     */
    public function answer(string $method, string $path, Response $response, array $server = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']): null|string
    {
        $request = Request::create('https://msp.test' . $path, $method, server: $server);
        $request->setSession($this->session);

        $this->subscriber->onKernelResponse(new ResponseEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        }, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response->headers->get(AnchorAfterFormSubscriber::HEADER);
    }
}
