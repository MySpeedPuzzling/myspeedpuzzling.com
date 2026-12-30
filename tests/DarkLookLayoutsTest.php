<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A page with its own <html> has nothing of base.html.twig: without the dark look it flashes white on a dark phone. So it
 * carries the look, or it stays light on purpose and says why here and in docs/features/dark-mode.md "Pages that stay light".
 */
final class DarkLookLayoutsTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../templates/';

    private const string DOC = __DIR__ . '/../docs/features/dark-mode.md';

    /** Layout => why it is light for everybody */
    public const array LIGHT_ON_PURPOSE = [
        'analytics_studio/layout.html.twig' => 'a commentator\'s second screen with a sheet of its own',
        'collections/labels.html.twig' => 'printed',
        'collections/print.html.twig' => 'printed',
        'competition_display/display.html.twig' => 'a venue screen or an overlay in a stream',
        'competition_display/not_found.html.twig' => 'the 404 of a display',
        'league/embed.html.twig' => 'a frame on an organiser\'s website, which chooses its colours',
        'league/embed_not_found.html.twig' => 'the 404 of that frame',
        'league/ranking/embed.html.twig' => 'a frame on an organiser\'s website, which chooses its colours',
        'league_manage/puzzle_plan_print.html.twig' => 'printed',
        'live_results/_layout.html.twig' => 'results entry at an event: as it is until March 2027 (OnlineEventPages)',
        'live_results/competition_tags.html.twig' => 'printed',
        'live_results/name_tags.html.twig' => 'printed',
        'online_broadcast_seat/gone.html.twig' => 'the 404 of a commentator\'s seat',
        'online_broadcast_seat/page.html.twig' => 'the Broadcast of an online event: as it is until March 2027',
        'online_program/gone.html.twig' => 'transparent and empty in a stream',
        'online_program/page.html.twig' => 'the picture of a stream',
        'online_rounds/links_qr_sheet.html.twig' => 'printed',
        'organizer_guide.html.twig' => 'a guide with a design of its own',
        'print_round_tables.html.twig' => 'printed',
        'profile_link/preview.html.twig' => 'meta tags for chat apps, nobody sees the page',
        'puzzled/story.html.twig' => 'the Puzzled story has colours of its own',
        'sandbox/gate.html.twig' => 'the sandbox only; drawn before the site knows who asks',
        'seating/print.html.twig' => 'printed',
        'standing/embed.html.twig' => 'a frame on an organiser\'s website, which chooses its colours',
        'standing/embed_not_found.html.twig' => 'the 404 of that frame',
    ];

    public function testEveryPageWithItsOwnHeadCarriesTheDarkLookOrSaysWhyNot(): void
    {
        $layouts = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TEMPLATES, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/<html[\s>]/', $source) !== 1) {
                continue;
            }

            $name = substr($file->getPathname(), strlen(self::TEMPLATES));
            $layouts[] = $name;

            if (isset(self::LIGHT_ON_PURPOSE[$name])) {
                self::assertFalse(self::has($source, 'bars'), "{$name} carries the dark look: take it off the list");

                continue;
            }

            self::assertTrue(self::has($source, 'bars'), "{$name} has its own <html>: it needs _dark_look.html.twig (see base.html.twig) or a reason in LIGHT_ON_PURPOSE");
            self::assertSame(str_contains($source, "encore_entry_link_tags('app')"), self::has($source, 'sheet'), "{$name}: the dark sheet comes with the site's own, and only with it");
            self::assertTrue(self::has($source, 'sheet') || self::has($source, 'first_paint'), "{$name}: the bars alone turn no colour");
        }

        self::assertContains('base.html.twig', $layouts);
        self::assertSame([], array_values(array_diff(array_keys(self::LIGHT_ON_PURPOSE), $layouts)), 'listed, but no layout any more');
    }

    public function testTheDocListsThePagesThatStayLight(): void
    {
        $doc = (string) file_get_contents(self::DOC);

        foreach (array_keys(self::LIGHT_ON_PURPOSE) as $name) {
            self::assertStringContainsString('`' . substr($name, 0, -strlen('.html.twig')) . '`', $doc);
        }
    }

    private static function has(string $source, string $part): bool
    {
        // Something may follow it: the pages without a script say so there
        return str_contains($source, "include('_dark_look.html.twig', {part: '{$part}'");
    }
}
