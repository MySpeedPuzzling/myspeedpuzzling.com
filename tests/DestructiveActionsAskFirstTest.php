<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * One tap must not lose data that cannot be brought back: every form posting to one of these routes asks first
 * (`data-turbo-confirm`, plus `onsubmit` where Turbo is off for the form, since Turbo then does not ask) and gives the
 * iOS app its destructive-alert hint (`data-native-confirm-*`). A stray tap on the result menu's Delete removed a
 * player's result on production (2026-12-10).
 */
final class DestructiveActionsAskFirstTest extends TestCase
{
    /**
     * Route => why it cannot be undone
     */
    private const array ROUTES = [
        'delete_time' => 'the result, its photos, predictions and reactions',
        'delete_collection' => 'the collection with everything noted about the puzzles in it',
        'feature_request_delete' => 'the suggestion and its comments',
        'collection_remove' => 'the collection item with its comment, copies, field values and copy photos',
        'sellswap_remove' => 'the listing with its price, condition and photos; open requests are closed',
        'unlisted_puzzle_remove' => 'the unlisted puzzle with its results; reading the same file again does not bring it back',
        'unlisted_pairing_undo' => 'the results and puzzles the pairing added; it is never suggested again',
        'copy_photos_remove' => 'the photo of a copy',
        'event_photo_delete' => "an event's photo, official or from the community",
        'previously_owned_delete' => 'the entry of a puzzle that left home, its field values and photos',
        'sellswap_mark_sold_to_player' => 'the listing leaves the list as sold',
        'social_unlink' => 'a way to sign in; the apps cannot connect it again',
        'push_device_remove' => 'the phone gets no notification until the app is opened on it again',
        'puzzle_suggestion_take_back' => 'the suggestion with its photo; sent again, it waits at the end of the line',
        'imported_results_leave' => 'the player leaves every result the importer added - only the importer can add them back',
    ];

    /**
     * Opened by a link, these routes only show what goes; the form on that page removes it, and asks
     */
    private const array SHOW_WHAT_GOES_FIRST = ['unlisted_puzzle_remove'];

    public function testEveryDestructiveFormAsksFirst(): void
    {
        $found = array_fill_keys(array_keys(self::ROUTES), 0);
        $problems = [];

        foreach ($this->templates() as $path => $content) {
            // A form tag may hold Twig ({% if xp > 0 %}) - its `>` does not end the tag
            preg_match_all('/<form\b(?:\{\{.*?\}\}|\{%.*?%\}|[^>])*>/s', $content, $forms, PREG_OFFSET_CAPTURE);

            foreach ($forms[0] as [$tag, $offset]) {
                if (preg_match("/path\\('([a-z_]+)'/", $tag, $route) !== 1 || !isset(self::ROUTES[$route[1]])) {
                    continue;
                }

                $found[$route[1]]++;
                $where = sprintf('%s:%d (%s)', $path, substr_count(substr($content, 0, $offset), "\n") + 1, $route[1]);

                if (str_contains($tag, 'data-turbo-confirm=') === false) {
                    $problems[] = $where . ' has no data-turbo-confirm';
                }

                if (str_contains($tag, 'data-native-confirm-button=') === false) {
                    $problems[] = $where . ' has no data-native-confirm-button for the iOS alert';
                }

                if (str_contains($tag, 'data-turbo="false"') && str_contains($tag, 'onsubmit=') === false) {
                    $problems[] = $where . ' turns Turbo off, so data-turbo-confirm never asks - add onsubmit';
                }
            }

            if (preg_match_all("/<a\\b[^>]*path\\('(" . implode('|', array_diff(array_keys(self::ROUTES), self::SHOW_WHAT_GOES_FIRST)) . ")'/s", $content, $links) > 0) {
                foreach ($links[1] as $linkedRoute) {
                    $problems[] = sprintf('%s links to %s - a destructive action is a form that asks, never a link', $path, $linkedRoute);
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));

        foreach ($found as $route => $count) {
            self::assertGreaterThan(0, $count, sprintf('No form posts to %s any more - update this test', $route));
        }
    }

    /**
     * The site's own question (assets/question.js) opens only where the page names its verb. The results desk and the admin
     * pages have none yet: they keep the browser's box.
     */
    public function testEveryQuestionOfAPlayersPageNamesItsVerb(): void
    {
        $browsersBox = ['unofficial_results/_desk_section.html.twig'];
        $named = 0;
        $problems = [];

        foreach ($this->templates() as $path => $content) {
            if (str_starts_with($path, 'admin/') || in_array($path, $browsersBox, true)) {
                continue;
            }

            $content = (string) preg_replace('/\{#.*?#\}/s', '', $content);

            if (preg_match('/return (window\.)?confirm\(/', $content) === 1) {
                $problems[] = $path . ' asks with confirm() of its own - data-turbo-confirm, and askFirst() where Turbo is off';
            }

            preg_match_all('/<(?:form|button|a)\b(?:\{\{.*?\}\}|\{%.*?%\}|[^>])*>/s', $content, $tags);

            foreach ($tags[0] as $tag) {
                if (str_contains($tag, 'data-turbo-confirm=') === false) {
                    continue;
                }

                $named++;

                if (str_contains($tag, 'data-native-confirm-button=') === false) {
                    $problems[] = $path . ' asks without data-native-confirm-button: ' . $tag;
                }

                if (str_contains($tag, 'data-turbo="false"') && str_contains($tag, 'askFirst(event)') === false) {
                    $problems[] = $path . ' turns Turbo off without askFirst(event): ' . $tag;
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
        self::assertGreaterThan(30, $named);
    }

    /**
     * Hosts press Enter fast in a live round: an organiser's question never opens on the button that does it
     */
    public function testAnOrganisersQuestionOpensOnCancel(): void
    {
        $dialog = (string) file_get_contents(dirname(__DIR__) . '/templates/organizer/_confirm_dialog.html.twig');

        self::assertSame(1, preg_match_all('/<button\b[^>]*\bautofocus\b[^>]*>/', $dialog, $focused));
        self::assertStringContainsString('organizer-confirm#no', $focused[0][0]);
        self::assertStringNotContainsString('focus(', (string) preg_replace('/closed\(\) \{.*?\n    \}/s', '', (string) file_get_contents(dirname(__DIR__) . '/assets/controllers/organizer_confirm_controller.js')));
    }

    /**
     * @return iterable<string, string>
     */
    private function templates(): iterable
    {
        $root = dirname(__DIR__) . '/templates';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);

            if ($file->getExtension() !== 'twig') {
                continue;
            }

            $content = file_get_contents($file->getPathname());
            assert(is_string($content));

            yield substr($file->getPathname(), strlen($root) + 1) => $content;
        }
    }
}
