<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Don't show this result yet" → "When an event starts" (docs/features/hidden-results.md §4): the rounds come as the
 * "Competition / event" picker's cards in a searchable picker - what it shows, finds and posts, a refused submit's
 * round kept, the empty-field stop, and the plain select when the answer has no cards. The real controller and the real
 * Tom Select in jsdom (tests/hidden-until-harness.mjs); the endpoint's answer is HiddenUntilRoundsEndpointTest's.
 */
final class HiddenUntilScriptTest extends TestCase
{
    private const string ROUND_A = '018d0005-0000-0000-0000-000000000001';
    private const string ROUND_B = '018d0005-0000-0000-0000-000000000002';
    private const string GONE = '018d0005-0000-0000-0000-000000000009';

    public function testRoundsAreTheEventPickersCardsUnderTheirEvent(): void
    {
        $facts = $this->scenario(['name' => 'cards']);

        self::assertTrue($facts['picker']);
        self::assertSame(1, $facts['fetched']);
        self::assertIsString($facts['header']);
        self::assertStringContainsString('competition-optgroup-logo', $facts['header']);
        self::assertStringContainsString('<span>Teams 1000</span>', $facts['header'], 'one piece in the flex header, else a search highlight splits it into columns');
        self::assertSame(['Teams', 'Final'], $facts['rows']);
        self::assertSame('Teams', $facts['shown'], 'the chosen round shows as its card');
        self::assertFalse($facts['isOpen'], 'picking closes it (the keyboard goes away on mobile)');
        self::assertSame(self::ROUND_A, self::posted($facts, 'round'));
        self::assertSame('Teams 1000 – Teams · Sat 12 Dec, 13:00', self::posted($facts, 'round_label'));
    }

    public function testASeriesNameFindsItsRounds(): void
    {
        self::assertSame([self::ROUND_A, self::ROUND_B], $this->scenario(['name' => 'search', 'typed' => 'canadian'])['rows']);

        $none = $this->scenario(['name' => 'search', 'typed' => 'zzz']);
        self::assertSame([], $none['rows']);
        self::assertSame('No round matches', $none['noResults']);
    }

    public function testARefusedSubmitsRoundIsKept(): void
    {
        $listed = $this->scenario(['name' => 'kept', 'chosen' => self::ROUND_A, 'label' => 'old words']);
        self::assertSame(self::ROUND_A, $listed['value']);
        self::assertIsString($listed['itemHtml']);
        self::assertStringContainsString('competition-option', $listed['itemHtml'], 'the list\'s card replaces the page\'s words');
        self::assertSame(2, $listed['optionCount']);

        $gone = $this->scenario(['name' => 'kept', 'chosen' => self::GONE, 'label' => '<b>Gone</b> round']);
        self::assertSame(self::GONE, $gone['value'], 'a round no longer listed stays, so the server\'s message is about it');
        self::assertSame('&lt;b&gt;Gone&lt;/b&gt; round', $gone['itemHtml'], 'shown as words, never as HTML');
        self::assertSame(self::GONE, self::posted($gone, 'round'));
    }

    public function testAnEmptyRoundStopsTheSubmitOnThePicker(): void
    {
        $facts = $this->scenario(['name' => 'missing']);

        self::assertTrue($facts['prevented']);
        self::assertTrue($facts['controlRed']);
        self::assertSame('Choose when', $facts['message']);
        self::assertFalse($facts['controlRedAfterPick']);
    }

    public function testAnAnswerWithoutCardsKeepsThePlainSelect(): void
    {
        $facts = $this->scenario(['name' => 'plain', 'plain' => true]);

        self::assertFalse($facts['picker']);
        self::assertSame(['Choose a round…', 'Teams 1000 – Teams · Sat 12 Dec, 13:00', 'Teams 1000 – Final · Sat 12 Dec, 15:00'], $facts['options']);
        self::assertSame(['Teams 1000'], $facts['groups']);
        self::assertSame(self::ROUND_B, self::posted($facts, 'round'));
    }

    public function testAReconnectBuildsOnePickerAgainWithThePickKept(): void
    {
        $facts = $this->scenario(['name' => 'reconnect']);

        self::assertTrue($facts['restored'], 'disconnect gives the plain select back (Turbo cache)');
        self::assertTrue($facts['picker']);
        self::assertSame(1, $facts['wrappers']);
        self::assertSame(self::ROUND_B, $facts['valueAfter'], 'the round picked before the page was cached stays picked');
        self::assertSame('Final', $facts['shownAfter']);
        self::assertSame(self::ROUND_B, self::posted($facts, 'round'));
    }

    /**
     * @param array<string, mixed> $facts
     */
    private static function posted(array $facts, string $field): mixed
    {
        self::assertIsArray($facts['posted']);

        return $facts['posted']['hidden_until[' . $field . ']'] ?? null;
    }

    /**
     * @param array<string, mixed> $scenario
     * @return array<string, mixed>
     */
    private function scenario(array $scenario): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/hidden-until-harness.mjs']);
        $process->setInput((string) json_encode([$scenario], JSON_THROW_ON_ERROR));
        $process->setTimeout(120);
        $process->mustRun();

        /** @var list<array<string, mixed>> $answers */
        $answers = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertCount(1, $answers);

        return $answers[0];
    }
}
