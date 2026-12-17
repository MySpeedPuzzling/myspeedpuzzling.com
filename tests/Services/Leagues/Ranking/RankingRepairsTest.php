<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerRankingWho;
use SpeedPuzzling\Web\Message\ConfirmRankingPerson;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Message\SplitRankingPerson;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * What the organiser put right stays put right (docs/features/leagues/ranking.md "Repairs hold") - whatever is imported,
 * published or counted again afterwards. Asked by the person rows themselves: the same id, name and account, not only
 * the same grouping.
 */
final class RankingRepairsTest extends KernelTestCase
{
    use WithRankingData;

    private const string ANNA = PlayerFixture::PLAYER_REGULAR;

    private RankingData $data;
    private string $importId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->data = $this->rankingData();
        $this->importId = Uuid::uuid7()->toString();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function repairs(): iterable
    {
        foreach (['name', 'merge', 'merge the other way', 'split', 'connect', 'connect after a merge', 'confirm', 'answer', 'somebody else'] as $repair) {
            yield $repair => [$repair];
        }
    }

    #[DataProvider('repairs')]
    public function testARepairHoldsOverTheGrowingListACorrectedOneAndTheNightlyCheck(string $repair): void
    {
        $ranking = $this->data->ranking();
        $this->import($ranking, self::theList());
        $this->repair($ranking, $repair);
        $lines = $this->linesWithPeople($ranking);
        $people = $this->people($ranking);

        // The same list
        $this->import($ranking, self::theList(), replaces: true);
        self::assertSame([$lines, $people], [$this->linesWithPeople($ranking), $this->people($ranking)]);

        // In another order of rows, and one event more for somebody of one line so far
        $this->import($ranking, [RankingData::imported('Zoe Field', 'Cup 5', '2026-05-10', 11), ...array_reverse(self::theList())], replaces: true);
        self::assertSame($lines, array_diff_key($this->linesWithPeople($ranking), ['2026-05-10 Zoe Field 11' => true]));
        self::assertSame($people, $this->people($ranking));

        // Corrected: other points, an event's name and a day
        $corrected = array_map(static fn (RankingImportedLine $line): RankingImportedLine => match ($line->eventName) {
            'Cup 2' => RankingData::imported($line->name, 'Cup Two', $line->day, intdiv($line->points, 100) + 1),
            'Cup 3' => RankingData::imported($line->name, $line->eventName, '2026-03-11', intdiv($line->points, 100)),
            default => $line,
        }, self::theList());
        $this->import($ranking, $corrected, replaces: true);
        self::assertSame(array_values($lines), array_values($this->linesWithPeople($ranking)));
        self::assertSame($people, $this->people($ranking));

        $afterCorrection = $this->linesWithPeople($ranking);
        $this->recalculate($ranking);
        self::assertSame([$afterCorrection, $people], [$this->linesWithPeople($ranking), $this->people($ranking)]);

        // Taken out whole and brought again: nothing is left but the answers
        $this->data->bus->dispatch(new RemoveRankingImport($ranking, $this->importId));
        self::assertSame([], $this->linesWithPeople($ranking));
        $this->importId = Uuid::uuid7()->toString();
        $this->import($ranking, self::theList());
        $touched = self::touchedBy($repair);
        self::assertSame(array_intersect_key($lines, $touched), array_intersect_key($this->linesWithPeople($ranking), $touched));
    }

    #[DataProvider('repairs')]
    public function testARepairHoldsWhenARoundIsTakenBackAndPublishedAgain(string $repair): void
    {
        if ($repair === 'connect after a merge') {
            self::markTestSkipped('The same as a merge here');
        }

        $rounds = [];

        foreach (self::theList() as $line) {
            $rounds[$line->day][$line->eventName][$line->name] = 3600 - intdiv($line->points, 100);
        }

        $ids = [];

        foreach ($rounds as $day => $events) {
            foreach ($events as $event => $results) {
                $ids[] = $this->data->event($event, $day . ' 10:00:00', $results)['round'];
            }
        }

        $ranking = $this->data->ranking();
        $this->repair($ranking, $repair);
        $lines = $this->linesWithPeople($ranking);
        $people = $this->people($ranking);

        foreach ($ids as $roundId) {
            $this->data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => $roundId]);
            $this->countRound($ranking, $roundId);
            $this->data->database->executeStatement("UPDATE competition_round SET results_published_at = '2026-12-01' WHERE id = :id", ['id' => $roundId]);
            $this->countRound($ranking, $roundId);
        }

        $this->recalculate($ranking);
        $touched = self::touchedBy($repair, rounds: true);
        self::assertSame(self::withoutPoints($lines, $touched), self::withoutPoints($this->linesWithPeople($ranking), $touched));
        self::assertSame(array_intersect_key($people, array_flip(array_filter(self::withoutPoints($lines, $touched)))), array_intersect_key($this->people($ranking), array_flip(array_filter(self::withoutPoints($lines, $touched)))));
    }

    public function testACorrectedNameKeepsThePersonAndWhatTheOrganiserSaidAboutThem(): void
    {
        $ranking = $this->data->ranking();
        $this->import($ranking, [RankingData::imported('Ana Kovar', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)]);
        $this->data->bus->dispatch(new NameRankingPerson($ranking, $this->personOf($ranking, 'Ana Kovar'), 'Anna K., Brno'));
        $people = $this->people($ranking);

        $this->import($ranking, [RankingData::imported('Anna Kovar', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)], replaces: true);
        self::assertSame($people, $this->people($ranking));

        // Quite another name in its place is somebody else
        $this->import($ranking, [RankingData::imported('Zoe Field', 'Cup 1', '2026-01-10', 40), RankingData::imported('Kim Marsh', 'Cup 1', '2026-01-10', 30)], replaces: true);
        self::assertArrayNotHasKey($this->personOf($ranking, 'Zoe Field'), $people);
    }

    public function testTheAccountWinsOverAnEarlierAnswerAndTheRestIsAsked(): void
    {
        $first = $this->data->event('Winter', '2026-01-10 10:00:00', ['Anna Kovar' => 1800]);
        $second = $this->data->event('Spring', '2026-02-10 10:00:00', ['Anna Kovar' => 1800]);
        $this->data->event('Summer', '2026-03-10 10:00:00', ['Anna Novak' => ['seconds' => 1800, 'player' => self::ANNA]]);
        $ranking = $this->data->ranking();
        $kovar = $this->personOf($ranking, 'Anna Kovar');
        $novak = $this->personOf($ranking, 'Anna Novak');
        $this->data->bus->dispatch(new ConfirmRankingPerson($ranking, $kovar));

        // The confirmed participant connects the account - quite another round is counted first
        $this->connectParticipant($second['participants']['Anna Kovar'], self::ANNA);
        $next = $this->data->event('Autumn', '2026-04-10 10:00:00', ['Zoe Field' => 1800]);
        $this->countRound($ranking, $next['round']);

        self::assertSame($novak, $this->personOf($ranking, 'Anna Kovar', '2026-02-10'));
        self::assertSame($kovar, $this->personOf($ranking, 'Anna Kovar', '2026-01-10'));
        // "You said these are one person, and one of them has Anna Novak's account"
        self::assertSame([[$novak, $kovar]], $this->pairsAsked($ranking));

        // The other one connects as well: nobody is left to ask about
        $this->connectParticipant($first['participants']['Anna Kovar'], self::ANNA);
        $this->recalculate($ranking);
        self::assertSame($novak, $this->personOf($ranking, 'Anna Kovar', '2026-01-10'));
        self::assertSame([], $this->pairsAsked($ranking));
        self::assertSame(1, $this->accounts($ranking));
    }

    public function testACodeInTheListAgainWinsOverAnEarlierAnswer(): void
    {
        $this->data->event('Summer', '2026-03-10 10:00:00', ['Anna Novak' => ['seconds' => 1800, 'player' => self::ANNA]]);
        $ranking = $this->data->ranking();
        $list = static fn (null|string $code): array => [RankingData::imported('Anna Kovar', 'Cup 1', '2025-01-10', 40, code: $code), RankingData::imported('Anna Kovar', 'Cup 2', '2025-02-10', 40, code: $code)];
        $this->import($ranking, $list(null));
        $this->data->bus->dispatch(new ConfirmRankingPerson($ranking, $this->personOf($ranking, 'Anna Kovar')));

        $this->import($ranking, $list($this->codeOf(self::ANNA)), replaces: true);
        self::assertSame($this->personOf($ranking, 'Anna Novak'), $this->personOf($ranking, 'Anna Kovar', '2025-01-10'));
        self::assertSame($this->personOf($ranking, 'Anna Novak'), $this->personOf($ranking, 'Anna Kovar', '2025-02-10'));
        self::assertSame([], $this->pairsAsked($ranking));
    }

    public function testSomebodyElseWhoConnectsTheAccountOfTheKnownOneIsThem(): void
    {
        $this->data->event('Winter', '2026-01-10 10:00:00', ['Mia' => ['seconds' => 1800, 'player' => self::ANNA]]);
        $spring = $this->data->event('Spring', '2026-02-10 10:00:00', ['Mia' => 1800]);
        $ranking = $this->data->ranking();
        $waiting = $this->lineId($ranking, 'Mia', '2026-02-10');
        $this->data->bus->dispatch(new AnswerRankingWho($ranking, [$waiting => null]));
        self::assertNotSame($this->personOf($ranking, 'Mia', '2026-01-10'), $this->personOf($ranking, 'Mia', '2026-02-10'));

        $this->connectParticipant($spring['participants']['Mia'], self::ANNA);
        $this->recalculate($ranking);
        self::assertSame($this->personOf($ranking, 'Mia', '2026-01-10'), $this->personOf($ranking, 'Mia', '2026-02-10'));
        self::assertSame([], $this->pairsAsked($ranking));
        self::assertCount(1, $this->people($ranking));
    }

    public function testAReplacedParticipantOfAnEventWithTwoRoundsStaysOnePerson(): void
    {
        $this->data->event('Winter', '2026-01-10 10:00:00', ['Robin Vale' => 1800]);
        $spring = $this->data->event('Spring', '2026-02-10 10:00:00', ['Robin Vale' => 1800]);
        $secondRound = $this->data->round($spring['event'], 'Second', '2026-02-10 14:00:00');
        $this->data->results($spring['event'], $secondRound, ['Robin Vale' => ['participant' => $spring['participants']['Robin Vale'], 'seconds' => 1700]]);
        $ranking = $this->data->ranking();
        $robin = $this->personOf($ranking, 'Robin Vale');

        // Removed from the sheet and written in again, results and all; the rounds are counted one after the other
        $this->data->database->executeStatement("UPDATE competition_participant SET deleted_at = '2026-02-11' WHERE id = :id", ['id' => $spring['participants']['Robin Vale']]);
        [, $again] = $this->data->results($spring['event'], $spring['round'], ['Robin Vale' => 1800]);
        $this->data->results($spring['event'], $secondRound, ['Robin Vale' => ['participant' => $again['Robin Vale'], 'seconds' => 1700]]);
        $this->countRound($ranking, $spring['round']);
        $this->countRound($ranking, $secondRound);

        self::assertSame([$robin, $robin, $robin], array_values($this->linesWithPeople($ranking, withWaiting: true)));
        $next = $this->data->event('Summer', '2026-03-10 10:00:00', ['Robin Vale' => 1800]);
        $this->countRound($ranking, $next['round']);
        self::assertSame($robin, $this->personOf($ranking, 'Robin Vale', '2026-03-10'));
        self::assertSame(0, $this->sharedNames($ranking));
    }

    public function testMergingBackWhileTwoOfTheNameWaitInOneEvent(): void
    {
        $this->data->event('Winter', '2026-01-10 10:00:00', ['Kim Marsh' => 1800]);
        $this->data->event('Spring', '2026-02-10 10:00:00', ['Kim Marsh' => 1800]);
        $ranking = $this->data->ranking();
        $kim = $this->personOf($ranking, 'Kim Marsh');
        $this->data->bus->dispatch(new SplitRankingPerson($ranking, $kim, [$this->lineId($ranking, 'Kim Marsh', '2026-02-10')]));
        $this->data->event('Summer', '2026-03-10 10:00:00', ['Kim Marsh' => 1800, 'Kim Marsh#2' => 1900]);
        $this->recalculate($ranking);

        $this->data->bus->dispatch(new MergeRankingPeople($ranking, $kim, $this->personOf($ranking, 'Kim Marsh', '2026-02-10')));
        self::assertSame($kim, $this->personOf($ranking, 'Kim Marsh', '2026-02-10'));
        // Still two of them at the third event, so the name stays shared and they are asked about
        self::assertSame(1, $this->sharedNames($ranking));
        self::assertCount(2, array_filter($this->linesWithPeople($ranking, withWaiting: true), static fn (string $person): bool => $person === 'shared_name'));
    }

    private function repair(string $ranking, string $repair): void
    {
        $anna = $this->personOf($ranking, 'Anna Kovar');
        $bea = $this->personOf($ranking, 'Bea Kovar');
        $this->data->bus->dispatch(match ($repair) {
            'name' => new NameRankingPerson($ranking, $anna, 'Anna K., Brno'),
            'merge' => new MergeRankingPeople($ranking, $anna, $bea),
            'merge the other way', 'connect after a merge' => new MergeRankingPeople($ranking, $bea, $anna),
            'split' => new SplitRankingPerson($ranking, $anna, [$this->lineId($ranking, 'Anna Kovar', '2026-02-10')]),
            'connect' => new ConnectRankingPerson($ranking, $anna, $this->codeOf(self::ANNA)),
            'confirm' => new ConfirmRankingPerson($ranking, $anna),
            'answer' => new AnswerRankingWho($ranking, [$this->lineId($ranking, 'Mia', '2026-02-10') => $this->personOf($ranking, 'Mia')]),
            'somebody else' => new AnswerRankingWho($ranking, [$this->lineId($ranking, 'Mia', '2026-02-10') => null]),
            default => self::fail($repair),
        });

        if ($repair === 'connect after a merge') {
            $this->data->bus->dispatch(new ConnectRankingPerson($ranking, $bea, $this->codeOf(self::ANNA)));
        }
    }

    /**
     * @return array<string, true> "<day> <name> <points>" of the people the repair was about
     */
    private static function touchedBy(string $repair, bool $rounds = false): array
    {
        $names = match ($repair) {
            'name', 'split', 'connect', 'confirm' => ['Anna Kovar'],
            'merge', 'merge the other way', 'connect after a merge' => ['Anna Kovar', 'Bea Kovar'],
            default => ['Mia'],
        };
        $touched = [];

        foreach (self::theList() as $line) {
            if (in_array($line->name, $names, true)) {
                $touched[$rounds ? $line->day . ' ' . $line->name : sprintf('%s %s %d', $line->day, $line->name, intdiv($line->points, 100))] = true;
            }
        }

        return $touched;
    }

    /**
     * @param array<string, string> $lines
     * @param array<string, true> $touched
     *
     * @return array<string, string>
     */
    private static function withoutPoints(array $lines, array $touched): array
    {
        $without = [];

        foreach ($lines as $line => $person) {
            $without[substr($line, 0, (int) strrpos($line, ' '))] = $person;
        }

        return array_intersect_key($without, $touched);
    }

    /**
     * @return list<RankingImportedLine>
     */
    private static function theList(): array
    {
        return [
            RankingData::imported('Anna Kovar', 'Cup 1', '2026-01-10', 40),
            RankingData::imported('Anna Kovar', 'Cup 2', '2026-02-10', 42),
            RankingData::imported('Anna Kovar', 'Cup 4', '2026-04-10', 44),
            RankingData::imported('Bea Kovar', 'Cup 3', '2026-03-10', 30),
            RankingData::imported('Zoe Field', 'Cup 1', '2026-01-10', 20),
            RankingData::imported('Mia', 'Cup 1', '2026-01-10', 10),
            RankingData::imported('Mia', 'Cup 2', '2026-02-10', 12),
        ];
    }

    /**
     * @param list<RankingImportedLine> $lines
     */
    private function import(string $ranking, array $lines, bool $replaces = false): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new ImportRankingPoints($ranking, $this->importId, $replaces, 'points.csv', $lines, true, PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    private function countRound(string $ranking, string $roundId): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRankingRound($ranking, $roundId), [new TransportNamesStamp(['sync'])]);
    }

    private function recalculate(string $ranking): void
    {
        $this->data->league($ranking);
        $this->data->bus->dispatch(new RecalculateRanking($ranking), [new TransportNamesStamp(['sync'])]);
    }

    private function connectParticipant(string $participantId, string $playerId): void
    {
        $this->data->database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => $playerId, 'id' => $participantId]);
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return strtoupper($code);
    }

    /**
     * @return array<string, string> "<day> <name> <points>" => the person's id, or why it waits
     */
    private function linesWithPeople(string $ranking, bool $withWaiting = true): array
    {
        $lines = [];

        foreach ($this->data->repository->points($this->data->league($ranking)) as $line) {
            $key = sprintf('%s %s %d', $line->day->format('Y-m-d'), $line->name, intdiv($line->points, 100));
            $lines[isset($lines[$key]) ? $key . ' again' : $key] = $line->person?->id->toString() ?? ($withWaiting ? $line->waitsBecause->value ?? '' : '');
        }

        ksort($lines);

        return $lines;
    }

    /**
     * @return array<string, array{null|string, null|string, bool}> person id => the shown name, the account, whether the organiser connected it
     */
    private function people(string $ranking): array
    {
        $people = [];

        foreach ($this->data->repository->people($this->data->league($ranking)) as $id => $person) {
            $people[$id] = [$person->shownName, $person->player?->id->toString(), $person->accountByOrganiser];
        }

        return $people;
    }

    private function accounts(string $ranking): int
    {
        return count(array_filter($this->people($ranking), static fn (array $person): bool => $person[1] !== null));
    }

    private function personOf(string $ranking, string $name, null|string $day = null): string
    {
        foreach ($this->data->repository->points($this->data->league($ranking)) as $line) {
            if ($line->name === $name && $line->person !== null && ($day === null || $line->day->format('Y-m-d') === $day)) {
                return $line->person->id->toString();
            }
        }

        self::fail('Nobody is ' . $name);
    }

    private function lineId(string $ranking, string $name, string $day): string
    {
        foreach ($this->data->repository->points($this->data->league($ranking)) as $line) {
            if ($line->name === $name && $line->day->format('Y-m-d') === $day) {
                return $line->id->toString();
            }
        }

        self::fail('No line of ' . $name);
    }

    /**
     * @return list<array{string, string}> the person the line went to, and who they may be too
     */
    private function pairsAsked(string $ranking): array
    {
        $pairs = [];

        foreach ($this->data->repository->points($this->data->league($ranking)) as $line) {
            if ($line->person !== null && $line->likelyPerson !== null) {
                $pairs[] = [$line->person->id->toString(), $line->likelyPerson->id->toString()];
            }
        }

        return $pairs;
    }

    private function sharedNames(string $ranking): int
    {
        return count($this->data->repository->sharedNames($this->data->league($ranking)));
    }
}
