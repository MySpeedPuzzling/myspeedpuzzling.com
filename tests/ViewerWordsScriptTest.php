<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The photo viewer shows names and captions as they were typed (assets/viewer_words.js): both controllers that open it,
 * with the real lightGallery, in jsdom (tests/viewer-words-harness.mjs).
 */
final class ViewerWordsScriptTest extends TestCase
{
    public function testNamesAndCaptionsAreShownAsTheyWereTyped(): void
    {
        $names = [
            'Sheep',
            'Sheep <Valais Blacknose>',
            'I <3 "Sheep" & it\'s <b>big</b>',
            '&lt;Sheep&gt;',
            // lightGallery would look these two up in the page
            '#1 Sheep',
            '.sheep',
        ];

        foreach ($this->opened($names) as $index => $shown) {
            $name = $names[$index];
            $picture = ['name' => $name, 'attributes' => ['alt', 'class', 'data-index', 'src'], 'beside' => ''];

            self::assertSame(['page' => [...$picture, 'caption' => $name, 'captionElements' => 0], 'photos' => [...$picture, 'caption' => '', 'captionElements' => 0]], $shown, $name);
        }
    }

    /**
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    private function opened(array $names): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/viewer-words-harness.mjs']);
        $process->setInput((string) json_encode($names, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(count($names), $answers);

        return $answers;
    }
}
