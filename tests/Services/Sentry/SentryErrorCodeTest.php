<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use Sentry\Event;
use SpeedPuzzling\Web\Services\Sentry\SentryErrorCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * The error code on the error pages (SentryErrorCode): the id of the error event the request sent, kept on that
 * request only - a FrankenPHP worker's next request starts without one - never a transaction's id, and nothing when
 * no event was sent. The rendering goes through the real `before_send` closure and the production templates.
 */
final class SentryErrorCodeTest extends KernelTestCase
{
    public function testAnErrorEventLeavesItsIdOnTheMainRequestOnly(): void
    {
        $stack = new RequestStack();
        $main = Request::create('/en/broken');
        $stack->push($main);
        $stack->push(Request::create('/_error')); // the error page renders in a sub-request
        $errorCode = new SentryErrorCode($stack);

        $warning = Event::createEvent();
        $exception = Event::createEvent();
        $errorCode->remember($warning);
        $errorCode->remember($exception);
        $errorCode->remember(Event::createTransaction());

        self::assertSame((string) $exception->getId(), $errorCode->ofThisRequest(), 'the latest error event, never a transaction');
        self::assertSame((string) $exception->getId(), $main->attributes->get(SentryErrorCode::REQUEST_ATTRIBUTE));

        // The worker's next request: a new Request object, no code
        $stack->pop();
        $stack->pop();
        $stack->push(Request::create('/en/fine'));
        self::assertNull($errorCode->ofThisRequest());

        $onlyTransaction = new RequestStack();
        $onlyTransaction->push(Request::create('/en/slow'));
        (new SentryErrorCode($onlyTransaction))->remember(Event::createTransaction());
        self::assertNull((new SentryErrorCode($onlyTransaction))->ofThisRequest());

        // Outside a request (console, Messenger) there is nothing to keep it on and nothing breaks
        $none = new SentryErrorCode(new RequestStack());
        $event = Event::createEvent();
        self::assertSame($event, $none->remember($event));
        self::assertNull($none->ofThisRequest());
    }

    public function testTheErrorPagesShowTheCodeOfTheEventTheRequestSent(): void
    {
        $container = self::getContainer();
        $stack = $container->get(RequestStack::class);
        $twig = $container->get(Environment::class);
        $beforeSend = $container->get('sentry.before_send');

        foreach (['bundles/TwigBundle/Exception/error500.html.twig', 'bundles/TwigBundle/Exception/error.html.twig'] as $template) {
            // No event sent (Sentry off, or dropped before before_send): no code, no empty line
            $stack->push($this->request('en'));
            $html = $twig->render($template, ['status_code' => 500, 'status_text' => 'Internal Server Error']);
            self::assertStringNotContainsString('data-test="error-code"', $html, $template);
            $stack->pop();

            $request = $this->request('en');
            $stack->push($request);
            $event = $beforeSend(Event::createEvent(), null);
            self::assertInstanceOf(Event::class, $event);
            $html = $twig->render($template, ['status_code' => 500, 'status_text' => 'Internal Server Error']);
            self::assertStringContainsString('Error code: <code class="user-select-all text-body">' . $event->getId() . '</code>', $html, $template);
            self::assertStringContainsString('include this code', $html, $template);
            $stack->pop();
        }

        // The generic page shows a code for server errors only: a 405 is no Sentry issue, an earlier warning's would mislead
        $request = $this->request('en');
        $request->attributes->set(SentryErrorCode::REQUEST_ATTRIBUTE, 'abc123');
        $stack->push($request);
        $html = $twig->render('bundles/TwigBundle/Exception/error.html.twig', ['status_code' => 405, 'status_text' => 'Method Not Allowed']);
        self::assertStringNotContainsString('data-test="error-code"', $html);
        $stack->pop();

        // Escaped though it is ours: the text around it is printed |raw
        $request = $this->request('en');
        $request->attributes->set(SentryErrorCode::REQUEST_ATTRIBUTE, '<b>x</b>');
        $stack->push($request);
        $html = $twig->render('bundles/TwigBundle/Exception/error500.html.twig', ['status_code' => 500, 'status_text' => '']);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>x</b>', $html);
        $stack->pop();

        // Every locale has both texts (no English fallback on a page in another language)
        foreach (['cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $request = $this->request($locale);
            $request->attributes->set(SentryErrorCode::REQUEST_ATTRIBUTE, 'abc123');
            $stack->push($request);
            $html = $twig->render('bundles/TwigBundle/Exception/error500.html.twig', ['status_code' => 500, 'status_text' => '']);
            self::assertStringContainsString('<code class="user-select-all text-body">abc123</code>', $html, $locale);
            self::assertStringNotContainsString('Error code', $html, $locale);
            self::assertStringNotContainsString('include this code', $html, $locale);
            $stack->pop();
        }
    }

    private function request(string $locale): Request
    {
        $request = Request::create('/' . $locale . '/broken');
        $request->setLocale($locale);
        self::getContainer()->get('translator')->setLocale($locale);

        return $request;
    }
}
