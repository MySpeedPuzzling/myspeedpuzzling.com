<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Emails;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The decision e-mails of artist page claims render in every locale (docs/features/artists/README.md "P6"): the
 * artist's name, the admin's words escaped, the button's link, no untranslated key.
 */
final class ArtistClaimEmailTemplatesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function templates(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield "approved $locale" => ['artist_claim_approved', 'editUrl', $locale];
            yield "rejected $locale" => ['artist_claim_rejected', 'forArtistsUrl', $locale];
        }
    }

    #[DataProvider('templates')]
    public function testRendersInEveryLocale(string $template, string $urlVariable, string $locale): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(TranslatorInterface::class)->setLocale($locale);

        $html = $container->get(Environment::class)->render("emails/{$template}.html.twig", [
            'artistName' => 'Clara <i>Brushwood</i>',
            'note' => 'See <script>alert(1)</script> you soon',
            $urlVariable => 'https://example.com/the-button-link',
        ]);

        self::assertStringContainsString('Clara &lt;i&gt;Brushwood&lt;/i&gt;', $html);
        self::assertStringContainsString('See &lt;script&gt;alert(1)&lt;/script&gt; you soon', $html);
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('https://example.com/the-button-link', $html);
        self::assertStringNotContainsString($template . '.', $html, 'Untranslated key');
    }

    #[DataProvider('templates')]
    public function testWithoutWordsFromTheTeam(string $template, string $urlVariable, string $locale): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(TranslatorInterface::class)->setLocale($locale);
        $translator = $container->get(TranslatorInterface::class);
        $label = $translator->trans($template === 'artist_claim_approved' ? 'artist_claim_approved.note_label' : 'artist_claim_rejected.reason_label', domain: 'emails', locale: $locale);

        $html = $container->get(Environment::class)->render("emails/{$template}.html.twig", [
            'artistName' => 'Clara Brushwood',
            'note' => null,
            $urlVariable => 'https://example.com/the-button-link',
        ]);

        self::assertStringContainsString('Clara Brushwood', $html);
        self::assertStringNotContainsString($label, $html);
    }
}
