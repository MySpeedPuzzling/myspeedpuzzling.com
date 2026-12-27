<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Terms, privacy policy and data deletion as pages and in the window over a sign-up in the apps
 * (templates/_legal_window.html.twig): the same text, and no link in the window that only shuts it.
 */
final class LegalWindowTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    #[DataProvider('texts')]
    public function testTheWindowHoldsTheTextOfThePage(string $address, string $title, bool $newTexts): void
    {
        $this->overrideFeatureFlagEnv('LEGAL_TEXTS_V2', $newTexts);
        $browser = self::createClient();

        $page = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.legal-window');
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));

        $window = $browser->request('GET', $address, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('<turbo-frame id="modal-frame">', trim((string) $browser->getResponse()->getContent()));
        self::assertSelectorTextSame('.modal-title', $title);
        self::assertSame($page->filter('.terms-of-service')->text(), $window->filter('.legal-window .terms-of-service')->text());

        $staying = ['/en/terms-of-service', '/en/privacy-policy', '/en/data-deletion'];
        $links = $window->filter('.legal-window a[href^="/"]')->each(static fn (Crawler $link): array => [(string) $link->attr('href'), $link->attr('data-turbo-frame')]);
        foreach ($links as [$href, $frame]) {
            self::assertSame(in_array(strtok($href, '#'), $staying, true) ? null : '_top', $frame, $href);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function texts(): iterable
    {
        yield 'terms' => ['/en/terms-of-service', 'Terms of service', false];
        yield 'new terms' => ['/en/terms-of-service', 'Terms of service', true];
        yield 'privacy' => ['/en/privacy-policy', 'Privacy policy', false];
        yield 'new privacy' => ['/en/privacy-policy', 'Privacy policy', true];
        yield 'data deletion' => ['/en/data-deletion', 'Data deletion', true];
    }
}
