<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\TestCase;

/**
 * Hotwire Native iOS 1.3.1 (#276) shows a page's snapshot on Back and when a tab is reselected: every layout the apps
 * can visit says `turbo-cache-control: no-cache`, so the apps always fetch the page fresh (V1-PLAN.md WP14; the
 * snapshot cache stays off while iOS is pinned to 1.3.1 - E-native-feel.md S7). A new layout (a template with its own
 * `<html>`) either carries the meta or is listed here with the reason the apps never visit it in a WebView.
 */
final class NativeSnapshotCacheTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../templates';

    private const string NO_CACHE_META = '<meta name="turbo-cache-control" content="no-cache">';

    /** Layout => why no app WebView ever visits it (so it has no snapshot to show) */
    public const array NOT_VISITED_IN_THE_APPS = [
        'asset-recovery.html.twig' => 'no Turbo; opens in the system browser (NativePathConfiguration::EXTERNAL_ROUTES)',
        'print_round_tables.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'live_results/name_tags.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'live_results/competition_tags.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'seating/print.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'online_rounds/links_qr_sheet.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'analytics_studio/layout.html.twig' => 'a venue screen without Turbo; opens in the system browser',
        'competition_display/display.html.twig' => 'a venue screen without Turbo; opens in the system browser',
        'competition_display/not_found.html.twig' => 'the display page\'s 404; opens in the system browser',
        'standing/embed.html.twig' => 'an <iframe> page for organisers\' websites; opens in the system browser',
        'standing/embed_not_found.html.twig' => 'the embed\'s 404; opens in the system browser',
        'league/embed.html.twig' => 'the league\'s <iframe> page for organisers\' websites (leagues PUB); opens in the system browser',
        'league/embed_not_found.html.twig' => 'the league embed\'s 404; opens in the system browser',
        'native/browser_ticket_used.html.twig' => 'the system browser\'s page of a used one-time link, never a WebView',
        'native/confirm_sign_in.html.twig' => 'the system browser\'s confirmation page of the social sign-in, never a WebView',
        'native/auth_callback.html.twig' => 'the https callback page of the social sign-in in the system browser (a sign-in that did not reach the app), never a WebView',
        'oauth2/consent.html.twig' => 'a third-party app\'s OAuth consent in that app\'s browser',
        'sandbox/gate.html.twig' => 'the sandbox\'s entry gate before the site, no Turbo; the apps open production',
    ];

    public function testEveryLayoutTheAppsVisitTurnsTheSnapshotCacheOff(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TEMPLATES, \FilesystemIterator::SKIP_DOTS));
        $layouts = [];

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/<html[\s>]/', $source) !== 1) {
                continue;
            }

            $name = ltrim(str_replace(realpath(self::TEMPLATES) ?: self::TEMPLATES, '', realpath($file->getPathname()) ?: ''), '/');
            $layouts[] = $name;

            if (array_key_exists($name, self::NOT_VISITED_IN_THE_APPS)) {
                continue;
            }

            self::assertStringContainsString(self::NO_CACHE_META, $source, "{$name} is a layout the apps can visit: it needs " . self::NO_CACHE_META . ' (or a reason in NOT_VISITED_IN_THE_APPS)');
        }

        self::assertContains('base.html.twig', $layouts);
        self::assertContains('live_results/_layout.html.twig', $layouts);

        foreach (array_keys(self::NOT_VISITED_IN_THE_APPS) as $listed) {
            self::assertContains($listed, $layouts, "{$listed} is listed but is no layout any more");
        }
    }
}
