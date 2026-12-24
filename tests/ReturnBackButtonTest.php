<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The button back to where the reader came from (templates/_return_back_button.html.twig): "Back to {title}", and a plain
 * "Back" when the address says no title.
 */
final class ReturnBackButtonTest extends KernelTestCase
{
    /**
     * @param array<string, string> $query
     */
    #[DataProvider('provideAddresses')]
    public function testItsWords(string $locale, array $query, string $expected): void
    {
        self::bootKernel();
        self::getContainer()->get(RequestStack::class)->push(new Request($query));
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $translator->setLocale($locale);

        $html = self::getContainer()->get(Environment::class)->render('_return_back_button.html.twig');

        self::assertSame($expected, (new Crawler($html))->filter('a[href="/en/events"]')->text());
    }

    public function testTheFallbackTitleNamesOnlyTheFallbackPage(): void
    {
        self::assertSame('Back to Meadow Cup', $this->words([]));
        self::assertSame('Back', $this->words(['return' => '/en/events']));
        self::assertSame('Back to Meadow Cup', $this->words(['return' => 'https://evil.example']), 'a refused address falls back');
    }

    /**
     * @param array<string, string> $query
     */
    private function words(array $query): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->get(RequestStack::class)->push(new Request($query));

        return (new Crawler(self::getContainer()->get(Environment::class)->render('_return_back_button.html.twig', [
            'fallbackUrl' => '/en/events/meadow-cup',
            'fallbackTitle' => 'Meadow Cup',
        ])))->filter('a')->text();
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'with a title' => ['en', ['return' => '/en/events', 'return_title' => 'Events'], 'Back to Events'];
        yield 'with an empty title' => ['en', ['return' => '/en/events', 'return_title' => ' '], 'Back'];

        foreach (['en' => 'Back', 'cs' => 'Zpět', 'de' => 'Zurück', 'es' => 'Volver', 'fr' => 'Retour', 'ja' => '戻る'] as $locale => $back) {
            yield 'without a title, ' . $locale => [$locale, ['return' => '/en/events'], $back];
        }
    }
}
