<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The field a player is searched in (assets/controllers/player_search_autocomplete_controller.js): the list is what the server
 * found for the word that stands there, in the shared row.
 */
final class PlayerSearchPickerScriptTest extends TestCase
{
    private const array ANSWERS = [
        'mar' => [['Mara Quill', 'MARA1', 'Old Town'], ['Marek Pine', 'PINE2', '']],
        'piper1' => [[null, 'PIPER1', '']],
    ];

    public function testAnotherWordHasItsOwnPeople(): void
    {
        $result = $this->search(['mar', 'piper1', 'mar']);

        $mar = [['Mara Quill', '#MARA1', 'Old Town'], ['Marek Pine', '#PINE2']];
        self::assertSame([$mar, [['#PIPER1']], $mar], $result['lists'], 'somebody found by the code stood below the people of the word before');
        self::assertStringEndsWith('Mara Quill #MARA1', $result['chosen'], 'after the face');
    }

    public function testALateAnswerToAnEarlierWordChangesNothing(): void
    {
        $result = $this->search(['mar', 'piper1'], slow: 'mar');

        self::assertSame(['PIPER1'], $result['last']);
        self::assertSame(['mar', 'piper1'], $result['asked']);
    }

    public function testAnOnlineEventsPageKeepsItsListUntilMarch(): void
    {
        self::assertSame([['Mara Quill #MARA1'], ['Marek Pine #PINE2']], $this->search(['mar'], town: false)['lists'][0]);
    }

    /**
     * @param list<string> $typed
     * @return array{lists: list<list<list<string>>>, last: list<string>, asked: list<string>, chosen: string}
     */
    private function search(array $typed, string $slow = '', bool $town = true): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $answers = array_map(static fn (array $people): array => array_map(static fn (array $person): array => [
            'value' => $person[1],
            'text' => '<div class="d-flex"><i></i><div data-player-words><span>' . ($person[0] ?? $person[1]) . '</span> <small>#' . $person[1] . '</small></div></div>',
            'town' => $person[2],
            'face' => ['id' => 'a1', 'label' => $person[0], 'code' => $person[1], 'avatar' => null, 'country' => null, 'hidden' => $person[0] === null],
        ], $people), self::ANSWERS);

        $process = new Process([$node, __DIR__ . '/player-search-picker-harness.mjs']);
        $process->setInput(json_encode(['answers' => $answers, 'typed' => $typed, 'slow' => $slow, 'town' => $town], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array{lists: list<list<list<string>>>, last: list<string>, asked: list<string>, chosen: string} $result */
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $result;
    }
}
