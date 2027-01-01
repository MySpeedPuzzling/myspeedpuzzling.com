<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\GroupSolvingTimeEdited;
use SpeedPuzzling\Web\Message\MarkImportedResultUnboxed;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateXpChainForSolve;
use SpeedPuzzling\Web\Value\DataImport\MarkUnboxedOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The repair of results the import saved without the "solved without the box" of their rows
 * (docs/features/data-import/writer.md). The lost mark is made here by taking it off in the database.
 */
final class MarkImportedResultUnboxedTest extends KernelTestCase
{
    use UnlistedScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testOnlyAnUntouchedResultWhoseRowSaysItIsMarkedAndNobodyIsTold(): void
    {
        $player = $this->seedPairingPlayer('mark-unboxed');
        $partner = $this->seedPairingPlayer('mark-partner');
        $brand = $this->seedBrand('Zqmark');
        $puzzle = $this->seedCataloguePuzzle('Zq Mark Harbour', 500, $brand);
        $typed = $this->typedResult($player, $puzzle, '2023-01-01', 5000);

        [$import, $sheet] = $this->importOf($player);
        $row = fn (string $day, null|int $seconds, array $more): string => $this->resultRow($import, $sheet, 'Zq Mark Harbour', 500, 'Zqmark', $day, $seconds, $more);
        $rows = [
            'solo' => $row('2024-03-01', 3100, ['withoutBox' => true]),
            'relaxed' => $row('2024-03-02', null, ['withoutBox' => true]),
            'pair' => $row('2024-03-03', 3300, ['withoutBox' => true, 'type' => 'duo', 'people' => ['#' . $partner->code]]),
            'silent row' => $row('2024-03-04', 3400, []),
            'edited' => $row('2024-03-05', 3500, ['withoutBox' => true]),
            'of a private puzzle' => $this->resultRow($import, $sheet, 'Zq Mark Own Copy', 500, 'Zqmark', '2024-03-06', 3600, ['withoutBox' => true]),
        ];
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Mark Own Copy');
        $this->addAndWork($import, $player);
        $this->pairUnlisted($player, $this->unlistedPuzzle($player, 'Zq Mark Own Copy')['id'], $puzzle);

        $ids = array_map(fn (string $rowId): string => self::text($this->rowNow($rowId)['solving_time_id']), $rows);
        $this->pairingDatabase()->executeStatement('UPDATE puzzle_solving_time SET unboxed = false WHERE player_id = :id', ['id' => $player->id->toString()]);
        $this->pairingDatabase()->update('puzzle_solving_time', ['seconds_to_solve' => 3499], ['id' => $ids['edited']]);
        $this->pairingEntityManager()->clear();
        $bells = $this->pairingCount('SELECT COUNT(*) FROM notification', []);
        $this->async()->reset();

        $asked = [...$ids, 'typed' => $typed, 'gone' => Uuid::uuid7()->toString()];
        $rest = ['silent row' => 'row_does_not_say_it', 'edited' => 'changed_since', 'typed' => 'not_of_an_import', 'gone' => 'not_found'];

        self::assertEquals(
            [...array_fill_keys(['solo', 'relaxed', 'pair', 'of a private puzzle'], 'would_mark'), ...$rest],
            array_map(fn (string $id): string => $this->mark($id, dryRun: true)->value, $asked),
        );
        self::assertSame([], $this->unboxedOf($ids));
        self::assertSame([], $this->sent());

        self::assertEquals(
            [...array_fill_keys(['solo', 'relaxed', 'pair', 'of a private puzzle'], 'marked'), ...$rest],
            array_map(fn (string $id): string => $this->mark($id, dryRun: false)->value, $asked),
        );
        self::assertSame(['solo', 'relaxed', 'pair', 'of a private puzzle'], $this->unboxedOf($ids));
        self::assertSame(MarkUnboxedOutcome::AlreadyUnboxed, $this->mark($ids['solo'], dryRun: false));

        // XP and achievements are counted again, also the partner's - and nobody hears of an edit nobody made
        $sent = $this->sent();
        $xpOf = [];

        foreach ($sent as $message) {
            self::assertNotInstanceOf(GroupSolvingTimeEdited::class, $message);

            if ($message instanceof RecalculateXpChainForSolve) {
                $xpOf[] = $message->solvingTimeId;
            }
        }

        self::assertSame([$ids['solo'], $ids['relaxed'], $ids['pair'], $ids['of a private puzzle']], $xpOf);
        self::assertContainsEquals(new RecalculateBadgesForPlayer($partner->id->toString()), $sent);
        self::assertSame($bells, $this->pairingCount('SELECT COUNT(*) FROM notification', []));
    }

    private function async(): InMemoryTransport
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);

        return $async;
    }

    /**
     * @return list<object>
     */
    private function sent(): array
    {
        $messages = [];

        foreach ($this->async()->getSent() as $envelope) {
            $messages[] = $envelope->getMessage();
        }

        return $messages;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function mark(string $solvingTimeId, bool $dryRun): MarkUnboxedOutcome
    {
        $outcome = self::getContainer()->get(MessageBusInterface::class)->dispatch(new MarkImportedResultUnboxed($solvingTimeId, $dryRun))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(MarkUnboxedOutcome::class, $outcome);
        $this->pairingEntityManager()->clear();

        return $outcome;
    }

    /**
     * @param array<string, string> $ids
     *
     * @return list<string>
     */
    private function unboxedOf(array $ids): array
    {
        return array_keys(array_filter($ids, fn (string $id): bool => $this->pairingDatabase()->fetchOne('SELECT unboxed FROM puzzle_solving_time WHERE id = :id', ['id' => $id]) === true));
    }
}
