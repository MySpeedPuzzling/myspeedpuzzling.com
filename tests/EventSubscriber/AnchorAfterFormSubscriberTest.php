<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\EventSubscriber\AnchorAfterFormSubscriber;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The place a form's redirect leads to, named on the page that the redirect ends at (assets/anchor_after_form.js goes there).
 * What Turbo sends - its own Accept with a form, kept through every redirect; another with a link - was measured with the
 * site's Turbo 8.0.23 in Chrome.
 */
final class AnchorAfterFormSubscriberTest extends WebTestCase
{
    private const string OF_A_FORM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';
    private const string OF_A_LINK = 'text/html, application/xhtml+xml';

    public function testARealFormNamesThePlaceThroughTwoRedirectsAndOnlyOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->token($browser);

        // "Show my photos of partners" of the privacy settings: straight to the page
        $this->ask($browser, 'POST', '/en/photos-on-my-profile/partners', self::OF_A_FORM, ['_token' => $token, 'show_partners_photos' => '1']);
        self::assertResponseRedirects('/en/settings/privacy#partners-photos');
        self::assertResponseNotHasHeader(AnchorAfterFormSubscriber::HEADER);

        $this->ask($browser, 'GET', '/en/settings/privacy', self::OF_A_FORM);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame(AnchorAfterFormSubscriber::HEADER, 'partners-photos');
        self::assertSelectorExists('#partners-photos');
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $this->ask($browser, 'GET', '/en/settings/privacy', self::OF_A_FORM);
        self::assertResponseNotHasHeader(AnchorAfterFormSubscriber::HEADER);
    }

    public function testThePlaceSurvivesASecondRedirect(): void
    {
        $exchange = new FormExchange();

        $exchange->answer('POST', '/en/puzzle-add', new RedirectResponse('/en/my-profile#hidden-results'));
        self::assertNull($exchange->answer('GET', '/en/my-profile', new RedirectResponse('/en/player-profile/1')));
        self::assertSame('hidden-results', $exchange->answer('GET', '/en/player-profile/1', new Response()));
    }

    public function testALaterRedirectMayNameAnotherPlace(): void
    {
        $exchange = new FormExchange();

        $exchange->answer('POST', '/en/a', new RedirectResponse('https://msp.test/en/b#first'));
        $exchange->answer('GET', '/en/b', new RedirectResponse('/en/c#m%C3%ADsto'));
        self::assertSame('m%C3%ADsto', $exchange->answer('GET', '/en/c', new Response()));
    }

    public function testAnAddressInAnotherAlphabetIsTheSamePage(): void
    {
        $exchange = new FormExchange();

        $exchange->answer('POST', '/ja/a', new RedirectResponse('/ja/%E3%83%97#place'));
        self::assertSame('place', $exchange->answer('GET', '/ja/%e3%83%97', new Response()));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, Response}>
     */
    public static function othersInBetween(): iterable
    {
        yield 'a link to the same page' => ['/en/page', ['HTTP_ACCEPT' => self::OF_A_LINK], new Response()];
        yield 'a frame' => ['/en/page', ['HTTP_ACCEPT' => self::OF_A_FORM, 'HTTP_TURBO_FRAME' => 'modal-frame'], new Response()];
        yield 'another page' => ['/en/other', ['HTTP_ACCEPT' => self::OF_A_FORM], new Response()];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('othersInBetween')]
    public function testNobodyElseGetsItOrTakesItAway(string $path, array $server, Response $response): void
    {
        $exchange = new FormExchange();
        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));

        self::assertNull($exchange->answer('GET', $path, $response, $server));
        self::assertSame('place', $exchange->answer('GET', '/en/page', new Response()));
    }

    /**
     * @return iterable<string, array{Response}>
     */
    public static function answersThatNameNothing(): iterable
    {
        yield 'a stream' => [new Response('', 200, ['Content-Type' => 'text/vnd.turbo-stream.html; charset=utf-8'])];
        yield 'an error' => [new Response('', 404)];
        yield 'shared by everybody' => [new Response('', 200, ['Cache-Control' => 'public, s-maxage=60'])];
    }

    #[DataProvider('answersThatNameNothing')]
    public function testOnlyAPageOfTheirOwnNamesIt(Response $response): void
    {
        $exchange = new FormExchange();
        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));

        self::assertNull($exchange->answer('GET', '/en/page', $response));
    }

    public function testItIsOverWithTheNextFormAndAfterAMinute(): void
    {
        $exchange = new FormExchange();
        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));
        $exchange->answer('POST', '/en/a', new Response('', 422));
        self::assertNull($exchange->answer('GET', '/en/page', new Response()), 'the form came back with its mistakes');

        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));
        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page'));
        self::assertNull($exchange->answer('GET', '/en/page', new Response()), 'the next form names no place');

        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));
        $exchange->clock->sleep(61);
        self::assertNull($exchange->answer('GET', '/en/page', new Response()));
    }

    public function testNothingIsKeptOfOtherForms(): void
    {
        foreach (
            [
            'without Turbo the browser keeps the place itself' => [['HTTP_ACCEPT' => 'text/html'], '/en/page#place'],
            'in a frame' => [['HTTP_ACCEPT' => self::OF_A_FORM, 'HTTP_TURBO_FRAME' => 'modal-frame'], '/en/page#place'],
            'to another site' => [['HTTP_ACCEPT' => self::OF_A_FORM], 'https://elsewhere.test/en/page#place'],
            ] as $case => [$server, $location]
        ) {
            $exchange = new FormExchange();
            $exchange->answer('POST', '/en/a', new RedirectResponse($location), $server);

            self::assertSame([], $exchange->session->all(), $case);
        }
    }

    public function testAVisitorWithoutASessionGetsNone(): void
    {
        $exchange = new FormExchange(hasSession: false);
        $exchange->answer('POST', '/en/a', new RedirectResponse('/en/page#place'));

        self::assertFalse($exchange->session->isStarted());
    }

    private function token(KernelBrowser $browser): string
    {
        $browser->request('GET', '/en/settings/privacy');

        return (string) $browser->getCrawler()->filter('form[action$="/photos-on-my-profile/partners"] input[name="_token"]')->attr('value');
    }

    /**
     * @param array<string, string> $fields
     */
    private function ask(KernelBrowser $browser, string $method, string $address, string $accept, array $fields = []): void
    {
        $browser->request($method, $address, $fields, server: ['HTTP_ACCEPT' => $accept]);
    }
}
