<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\EventSubscriber\PageLoadedAgainSubscriber;
use SpeedPuzzling\Web\Services\Session\NotingFlashBag;
use SpeedPuzzling\Web\Services\Session\TakenMessages;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\TrackedParts;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turbo loads a page a second time when its sheets are not those of the page on the screen: the one-time messages wait for
 * the load that is shown. With the site's own session, saved and read again between the requests.
 */
final class PageLoadedAgainSubscriberTest extends WebTestCase
{
    private const string PAGE = '/en/settings/privacy';
    private const string OF_A_FORM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';
    private const string OTHER_PARTS = '00000000';
    private const string WHOLE_PAGE = '<!DOCTYPE html><html><head><link rel="stylesheet" href="/a.css" data-turbo-track="reload"></head><body>Page</body></html>';

    public function testTheMessagesWaitForTheLoadThatIsShown(): void
    {
        $browser = $this->signedIn();
        $messages = [
            'success' => ['Invented one', 'Invented two'],
            'stays' => ['Invented three'],
            UndoOffer::FLASH => [new UndoOffer('/en/invented', PlayerFixture::PLAYER_REGULAR, [])->flash('Invented four')],
        ];
        $this->put($browser, $messages);

        $this->open($browser, self::OTHER_PARTS);
        self::assertResponseIsSuccessful();
        self::assertSame(PageLoadedAgainSubscriber::LOAD_AGAIN, $browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // All of them, in their order and each in its kind
        self::assertSame($messages, $this->session($browser)->getFlashBag()->peekAll());

        // The load that is shown brings no header
        $this->open($browser);
        self::assertEqualsCanonicalizing(['Invented one', 'Invented two', 'Invented three', 'Invented four'], $this->messages($browser));
        self::assertSelectorTextContains('main', 'Invented three');
        self::assertSelectorTextContains('#toast-container', 'Invented four');

        // Once more: used up, also with other parts
        $this->open($browser, self::OTHER_PARTS);
        self::assertNotSame(PageLoadedAgainSubscriber::LOAD_AGAIN, $browser->getResponse()->getContent());
        self::assertSame([], $this->messages($browser));
    }

    public function testThePageAFormLeadsToKeepsItsMessageToo(): void
    {
        $browser = $this->signedIn();
        $browser->request('GET', self::PAGE);
        $form = $browser->getCrawler()->filter('form[action$="/photos-on-my-profile/partners"]');
        self::assertCount(1, $form);
        $this->put($browser, ['success' => ['Invented one']]);

        // As fetch() does: the redirect is followed with the headers of the form
        $browser->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name="_token"]')->attr('value'), 'show_partners_photos' => '1'], server: $this->said(self::OTHER_PARTS) + ['HTTP_ACCEPT' => self::OF_A_FORM]);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSame(self::OTHER_PARTS, $browser->getRequest()->headers->get(TrackedParts::HEADER));
        self::assertSame(PageLoadedAgainSubscriber::LOAD_AGAIN, $browser->getResponse()->getContent());

        $this->open($browser);
        self::assertSame(['Invented one'], $this->messages($browser));
    }

    public function testAPageWithTheSamePartsIsShownAtOnce(): void
    {
        $browser = $this->signedIn();
        $this->open($browser);
        $parts = TrackedParts::ofPage((string) $browser->getResponse()->getContent());
        self::assertNotNull($parts);

        $this->put($browser, ['success' => ['Invented one']]);
        $this->open($browser, $parts);
        self::assertSame(['Invented one'], $this->messages($browser));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unclear(): iterable
    {
        yield 'empty' => [''];
        yield 'capitals' => ['ABCDEF01'];
        yield 'a line more' => ["00000000\n"];
        yield 'too long' => [str_repeat('0', 5000)];
        yield 'no number' => ['<script>'];
    }

    #[DataProvider('unclear')]
    public function testAnUnclearHeaderChangesNothing(string $header): void
    {
        self::assertFalse($this->isAnsweredAnew(Request::create('/en/page'), new Response(self::WHOLE_PAGE), $header));
    }

    /**
     * @return iterable<string, array{Request, Response}>
     */
    public static function othersThanAWholePage(): iterable
    {
        yield 'a form refused' => [Request::create('/en/page', 'POST'), new Response(self::WHOLE_PAGE, 422)];
        yield 'a form answered with a page' => [Request::create('/en/page', 'POST'), new Response(self::WHOLE_PAGE)];
        yield 'a redirect' => [Request::create('/en/page'), new RedirectResponse('/en/other', 303)];
        yield 'not found' => [Request::create('/en/page'), new Response(self::WHOLE_PAGE, 404)];
        yield 'a frame' => [Request::create('/en/page', server: ['HTTP_TURBO_FRAME' => 'modal-frame']), new Response(self::WHOLE_PAGE)];
        yield 'a stream' => [Request::create('/en/page'), new Response('<turbo-stream></turbo-stream>', 200, ['Content-Type' => 'text/vnd.turbo-stream.html; charset=utf-8'])];
        yield 'data' => [Request::create('/en/page'), new JsonResponse(['page' => self::WHOLE_PAGE])];
        yield 'a part of a page' => [Request::create('/en/page'), new Response('<p>Part</p>')];
        yield 'a file' => [Request::create('/en/page'), new StreamedResponse(static function (): void {
        }, 200, ['Content-Type' => 'text/html'])];
    }

    #[DataProvider('othersThanAWholePage')]
    public function testOnlyAWholePageIsEverReplaced(Request $request, Response $response): void
    {
        $before = clone $response;

        self::assertFalse($this->isAnsweredAnew($request, $response));
        self::assertSame($before->getContent(), $response->getContent());
        self::assertEquals($before->headers, $response->headers);
    }

    public function testTheSamePageAsAWholeOneIs(): void
    {
        self::assertTrue($this->isAnsweredAnew(Request::create('/en/page'), new Response(self::WHOLE_PAGE)));
    }

    public function testNothingOfOnePersonIsLeftForTheNext(): void
    {
        $browser = $this->signedIn();
        // One kernel for both, as in a worker
        $browser->disableReboot();
        $this->put($browser, ['success' => ['Invented one']]);
        $this->open($browser);
        self::assertSame(['Invented one'], $this->messages($browser));

        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->open($browser, self::OTHER_PARTS);
        self::assertNotSame(PageLoadedAgainSubscriber::LOAD_AGAIN, $browser->getResponse()->getContent());
        $this->open($browser);
        self::assertSame([], $this->messages($browser));
    }

    public function testTheMessagesAreBackBeforeTheSessionIsWritten(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $order = [];

        foreach ($dispatcher->getListeners(KernelEvents::RESPONSE) as $listener) {
            if (is_array($listener) && is_object($listener[0])) {
                $order[] = $listener[0]::class;
            }
        }

        $ours = array_search(PageLoadedAgainSubscriber::class, $order, true);
        $written = array_search(SessionListener::class, $order, true);
        self::assertIsInt($ours);
        self::assertIsInt($written);
        self::assertLessThan($written, $ours);
    }

    /**
     * The page took a message, and the one on the screen has other parts
     */
    private function isAnsweredAnew(Request $request, Response $response, string $header = self::OTHER_PARTS): bool
    {
        $taken = new TakenMessages();
        $session = new Session(new MockArraySessionStorage(), null, new NotingFlashBag($taken));
        $session->getFlashBag()->add('success', 'Invented one');
        $request->setSession($session);
        $request->headers->set(TrackedParts::HEADER, $header);
        self::assertSame(['Invented one'], $session->getFlashBag()->get('success'));

        new PageLoadedAgainSubscriber($taken)->onKernelResponse(
            new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response),
        );

        return $session->getFlashBag()->peek('success') === ['Invented one'];
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    /**
     * @param array<string, list<mixed>> $messages
     */
    private function put(KernelBrowser $browser, array $messages): void
    {
        $session = $this->session($browser);
        $session->getFlashBag()->setAll($messages);
        $session->save();
    }

    /**
     * The one of the signed-in browser, read anew
     */
    private function session(KernelBrowser $browser): FlashBagAwareSessionInterface
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $cookie = $browser->getCookieJar()->get($session->getName());
        self::assertNotNull($cookie);

        $session->setId($cookie->getValue());
        $session->start();

        return $session;
    }

    private function open(KernelBrowser $browser, null|string $parts = null): void
    {
        $browser->request('GET', self::PAGE, server: $parts === null ? [] : $this->said($parts));
    }

    /**
     * @return array<string, string>
     */
    private function said(string $parts): array
    {
        return ['HTTP_' . str_replace('-', '_', strtoupper(TrackedParts::HEADER)) => $parts];
    }

    /**
     * @return list<string> the made-up messages of the page, as they stand in it
     */
    private function messages(KernelBrowser $browser): array
    {
        preg_match_all('/Invented (?:one|two|three|four)/', (string) $browser->getResponse()->getContent(), $found);

        return array_values(array_unique($found[0]));
    }
}
