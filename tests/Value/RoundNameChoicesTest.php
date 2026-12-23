<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundNameChoices;

/**
 * A round name of the file the event has no round of is preselected only when it is beyond doubt
 * (participant-import-preview.md "As built: round names the event does not have").
 */
final class RoundNameChoicesTest extends TestCase
{
    /**
     * @param list<array{string, RoundCategory}> $rounds name + category, ids = "id-<index>"
     */
    #[DataProvider('guesses')]
    public function testGuess(string $name, array $rounds, null|string $expected): void
    {
        $eventRounds = [];
        foreach ($rounds as $index => [$roundName, $category]) {
            $eventRounds[] = new ParticipantImportRound('id-' . $index, $roundName, $category);
        }

        self::assertSame($expected, RoundNameChoices::guess($name, $eventRounds));
    }

    /**
     * @return iterable<string, array{string, list<array{string, RoundCategory}>, null|string}>
     */
    public static function guesses(): iterable
    {
        $soloAndPairs = [['Solo', RoundCategory::Solo], ['Pairs', RoundCategory::Duo]];

        yield 'a trailing number' => ['Solo 1', $soloAndPairs, 'id-0'];
        yield 'a trailing number, other case' => ['pairs 1', $soloAndPairs, 'id-1'];
        yield 'a trailing number glued on' => ['Pairs#2', $soloAndPairs, 'id-1'];
        yield 'the round has the number' => ['Solo', [['Solo 1', RoundCategory::Solo], ['Pairs 1', RoundCategory::Duo]], 'id-0'];
        yield 'spaces around the number' => ['  Final   Round 1 ', [['Final Round', RoundCategory::Solo], ['Qualification', RoundCategory::Solo]], 'id-0'];

        // Not beyond doubt: the organiser chooses
        yield 'two rounds of that name' => ['Solo 1', [['Solo', RoundCategory::Solo], ['Solo 2', RoundCategory::Solo]], null];
        yield 'two numbered rounds of that name' => ['Solo', [['Solo 1', RoundCategory::Solo], ['Solo 2', RoundCategory::Solo]], null];
        yield 'never by the kind alone' => ['Individual qualifier', $soloAndPairs, null];
        yield 'never by team words alone' => ['Teams heat', [['Solo', RoundCategory::Solo], ['Group race', RoundCategory::Team]], null];
        yield 'two rounds of the kind' => ['Solo heat', [['Qualification', RoundCategory::Solo], ['Final', RoundCategory::Solo]], null];
        yield 'two kinds named' => ['Solo and pairs', $soloAndPairs, null];
        yield 'no kind, no near name' => ['Morning heat', $soloAndPairs, null];
        yield 'a word inside another' => ['Semi Final', [['Final', RoundCategory::Solo], ['Qualification', RoundCategory::Solo]], null];
        yield 'no rounds at all' => ['Solo 1', [], null];
        yield 'a number on both sides' => ['Heat 2', [['Heat 1', RoundCategory::Solo], ['Pairs', RoundCategory::Duo]], null];
        yield 'a number on both sides, not by the kind either' => ['Solo 2', [['Solo 1', RoundCategory::Solo], ['Pairs', RoundCategory::Duo]], null];
    }

    public function testARoundTheFileNamesExactlyIsNeverGuessedForAnotherName(): void
    {
        $rounds = [new ParticipantImportRound('solo', 'Solo', RoundCategory::Solo), new ParticipantImportRound('pairs', 'Pairs', RoundCategory::Duo)];

        self::assertSame('solo', RoundNameChoices::guess('Solo 1', $rounds));
        self::assertNull(RoundNameChoices::guess('Solo 1', $rounds, ['solo']));
        self::assertSame('pairs', RoundNameChoices::guess('Pairs 1', $rounds, ['solo']));

        // "Solo Qualification" + "Solo Final", the file names "Solo Qualification" and "Solo Semifinal": no guess
        $qualificationAndFinal = [new ParticipantImportRound('q', 'Solo Qualification', RoundCategory::Solo), new ParticipantImportRound('f', 'Solo Final', RoundCategory::Solo)];
        self::assertNull(RoundNameChoices::guess('Solo Semifinal', $qualificationAndFinal, ['q']));

        // "Solo 1" + "Solo 2", the file names "Solo" and "Solo 1": "Solo" is never "Solo 2" - counted over all rounds
        $numbered = [new ParticipantImportRound('s1', 'Solo 1', RoundCategory::Solo), new ParticipantImportRound('s2', 'Solo 2', RoundCategory::Solo)];
        self::assertNull(RoundNameChoices::guess('Solo', $numbered, ['s1']));
    }

    public function testOnlyRoundsOfTheEventOrNoneAreTakenFromTheForm(): void
    {
        $rounds = [new ParticipantImportRound('round-a', 'Solo', RoundCategory::Solo)];
        $key = RoundNameChoices::keyOf('Solo 1');

        self::assertSame([$key => 'round-a'], RoundNameChoices::fromInput([$key => 'round-a'], $rounds));
        self::assertSame([$key => RoundNameChoices::NONE], RoundNameChoices::fromInput([$key => RoundNameChoices::NONE], $rounds));
        // A round of another event, an empty choice, a key that is none of ours, no list at all
        self::assertSame([], RoundNameChoices::fromInput([$key => 'round-of-another-event'], $rounds));
        self::assertSame([], RoundNameChoices::fromInput([$key => ''], $rounds));
        self::assertSame([], RoundNameChoices::fromInput(['Solo 1' => 'round-a'], $rounds));
        self::assertSame([], RoundNameChoices::fromInput('round-a', $rounds));

        // The key ignores case and repeated spaces, like the round names themselves
        self::assertSame($key, RoundNameChoices::keyOf('  solo   1 '));
    }
}
