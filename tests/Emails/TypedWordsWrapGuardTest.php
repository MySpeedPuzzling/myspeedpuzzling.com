<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Emails;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * What somebody typed may hold a long address. Without a place to break it makes the whole e-mail wider than a phone, so such
 * a text stands in `typed-words` (foundation-emails.css; docs/features/transactional-emails.md)
 */
final class TypedWordsWrapGuardTest extends TestCase
{
    /** Read by the moderators only, a plain page without our style sheet */
    private const array ADMINS_ONLY = ['content_report.html.twig'];

    public function testATypedTextWraps(): void
    {
        $emails = dirname(__DIR__, 2) . '/templates/emails';
        $typed = [];

        foreach (new Finder()->files()->in($emails)->name('*.twig') as $file) {
            if (str_contains($file->getContents(), '|nl2br') && !in_array($file->getRelativePathname(), self::ADMINS_ONLY, true)) {
                $typed[] = $file->getRelativePathname();
                self::assertStringContainsString('class="typed-words"', $file->getContents(), $file->getRelativePathname());
            }
        }

        self::assertContains('_competition_registration_payment.html.twig', $typed);
        self::assertMatchesRegularExpression('~\.typed-words p \{[^}]*overflow-wrap: anywhere;~', (string) file_get_contents(dirname($emails, 2) . '/public/css/foundation-emails.css'));
        self::assertStringContainsString('overflow-wrap: anywhere', (string) file_get_contents($emails . '/card/_note.html.twig'), 'a note quoted in a card, styled by itself');
    }
}
