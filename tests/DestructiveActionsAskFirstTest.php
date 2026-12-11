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
 * player's result on production (2026-12-10). A form that is itself the answer of a confirm dialog says so with
 * `data-confirm-step`.
 */
final class DestructiveActionsAskFirstTest extends TestCase
{
    /**
     * Route => why it cannot be undone
     */
    private const array ROUTES = [
        'delete_time' => 'the result, its photos, predictions and reactions',
        'collection_remove' => 'the collection item with its comment, copies, field values and copy photos',
        'sellswap_remove' => 'the listing with its price, condition and photos; open requests are closed',
        'sellswap_mark_sold_to_player' => 'the listing leaves the list as sold',
        'imported_results_leave' => 'the player leaves every result the importer added - only the importer can add them back',
    ];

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
                // The submit inside a confirm dialog of its own (the edit page's "Just to be sure..." modal)
                if (str_contains($tag, 'data-confirm-step')) {
                    continue;
                }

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

            if (preg_match_all("/<a\\b[^>]*path\\('(" . implode('|', array_keys(self::ROUTES)) . ")'/s", $content, $links) > 0) {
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
