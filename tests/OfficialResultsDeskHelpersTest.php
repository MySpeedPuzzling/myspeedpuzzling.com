<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The results desk's browser logic, executed by node (tests/official-results-desk-harness.mjs):
 * - the qualification helpers only pre-select - Top N with the entries tied at the cut, best of each country with
 *   pairs/teams counting for every member's country and entries without a country left to the organiser;
 * - the diff a helper applies, and "Seat them now" numbering after advancing;
 * - PendingChanges: nothing looks saved until the server answered `applied`/`unchanged` for exactly that value, the
 *   `from` sent is what the organiser saw, conflicts keep both values, replays keep their change id.
 */
final class OfficialResultsDeskHelpersTest extends TestCase
{
    private const array ENTRIES = [
        ['ref' => 'A', 'rank' => 1, 'qualified' => true, 'countries' => ['cz']],
        ['ref' => 'B', 'rank' => 2, 'qualified' => false, 'countries' => ['de']],
        ['ref' => 'C', 'rank' => 2, 'qualified' => true, 'countries' => ['us']],
        ['ref' => 'D', 'rank' => 4, 'qualified' => false, 'countries' => ['cz']],
        ['ref' => 'E', 'rank' => 5, 'qualified' => false, 'countries' => ['cz']],
        ['ref' => 'F', 'rank' => null, 'qualified' => false, 'countries' => ['sk']],
        ['ref' => 'G', 'rank' => null, 'qualified' => false, 'countries' => ['cz']],
        ['ref' => 'H', 'rank' => 6, 'qualified' => false, 'countries' => []],
        ['ref' => 'T', 'rank' => 7, 'qualified' => false, 'countries' => ['cz', 'de']],
    ];

    public function testTopNProposesByRankAndHighlightsTheTieAtTheCut(): void
    {
        [$three, $two, $four, $none, $all] = $this->runInNode([
            ['fn' => 'topN', 'entries' => self::ENTRIES, 'count' => 3],
            ['fn' => 'topN', 'entries' => self::ENTRIES, 'count' => 2],
            ['fn' => 'topN', 'entries' => self::ENTRIES, 'count' => 4],
            ['fn' => 'topN', 'entries' => self::ENTRIES, 'count' => 0],
            ['fn' => 'topN', 'entries' => self::ENTRIES, 'count' => 100],
        ]);

        self::assertSame(['selected' => ['A', 'B', 'C'], 'tiedAtCut' => []], $three);
        // Place 2 is shared - both proposed, both highlighted: the organiser decides
        self::assertSame(['selected' => ['A', 'B', 'C'], 'tiedAtCut' => ['B', 'C']], $two);
        self::assertSame(['selected' => ['A', 'B', 'C', 'D'], 'tiedAtCut' => []], $four);
        self::assertSame(['selected' => [], 'tiedAtCut' => []], $none);
        // Did not start and no result yet are never proposed
        self::assertSame(['selected' => ['A', 'B', 'C', 'D', 'E', 'H', 'T'], 'tiedAtCut' => []], $all);
    }

    public function testBestOfEachCountryCountsPairsForEveryMembersCountryAndLeavesNoCountryToTheOrganiser(): void
    {
        $withTie = [...self::ENTRIES, ['ref' => 'I', 'rank' => 4, 'qualified' => false, 'countries' => ['cz']]];

        [$one, $two, $tie] = $this->runInNode([
            ['fn' => 'bestOfEachCountry', 'entries' => self::ENTRIES, 'perCountry' => 1],
            ['fn' => 'bestOfEachCountry', 'entries' => self::ENTRIES, 'perCountry' => 2],
            ['fn' => 'bestOfEachCountry', 'entries' => $withTie, 'perCountry' => 2],
        ]);

        self::assertSame([
            'countries' => [
                ['country' => 'cz', 'selected' => ['A'], 'tiedAtCut' => []],
                ['country' => 'de', 'selected' => ['B'], 'tiedAtCut' => []],
                ['country' => 'us', 'selected' => ['C'], 'tiedAtCut' => []],
            ],
            'selected' => ['A', 'B', 'C'],
            'tiedAtCut' => [],
            'withoutCountry' => ['H'],
        ], $one);

        // The pair T (cz + de) is Germany's second best
        self::assertSame(['A', 'D', 'B', 'T', 'C'], self::path($two, 'selected'));

        self::assertSame(['country' => 'cz', 'selected' => ['A', 'D', 'I'], 'tiedAtCut' => ['D', 'I']], self::path($tie, 'countries', 0));
        self::assertSame(['D', 'I'], self::path($tie, 'tiedAtCut'));
    }

    /**
     * An advancement step's "Mark top N overall" (competition toolkit A8): the server's seed over every source round,
     * narrowed to this desk's ranked entries - another round's refs, and unranked ones, are never proposed here.
     */
    public function testTheOverallProposalIsNarrowedToThisRoundsRankedEntries(): void
    {
        [$narrowed, $nothing, $broken] = $this->runInNode([
            ['fn' => 'overallForRound', 'entries' => self::ENTRIES, 'answer' => [
                'selected' => [['ref' => 'A', 'roundId' => 'a'], ['ref' => 'X', 'roundId' => 'b'], ['ref' => 'B', 'roundId' => 'a'], ['ref' => 'C', 'roundId' => 'a'], ['ref' => 'F', 'roundId' => 'a']],
                'tiedAtCut' => ['B', 'C', 'X'],
            ]],
            ['fn' => 'overallForRound', 'entries' => self::ENTRIES, 'answer' => ['selected' => [], 'tiedAtCut' => []]],
            ['fn' => 'overallForRound', 'entries' => self::ENTRIES, 'answer' => null],
        ]);

        self::assertSame(['selected' => ['A', 'B', 'C'], 'tiedAtCut' => ['B', 'C']], $narrowed);
        self::assertSame(['selected' => [], 'tiedAtCut' => []], $nothing);
        self::assertSame(['selected' => [], 'tiedAtCut' => []], $broken);
    }

    /**
     * The Advance dialog prefilled from a declared step (competition toolkit A8): the step's choices, with what the
     * dialog cannot offer left out - a round it does not know or of another category, a distribution that does not fit
     * the targets any more (the organiser chooses), a map entry onto a round outside the step.
     */
    public function testTheAdvanceDialogIsPrefilledFromAStep(): void
    {
        $rounds = [
            ['id' => 'group-a', 'category' => 'solo'],
            ['id' => 'group-b', 'category' => 'solo'],
            ['id' => 'semi-1', 'category' => 'solo'],
            ['id' => 'semi-2', 'category' => 'solo'],
            ['id' => 'final', 'category' => 'solo'],
            ['id' => 'pairs', 'category' => 'duo'],
        ];
        $step = [
            'id' => 'step',
            'sourceRoundIds' => ['group-a', 'group-b'],
            'targetRoundIds' => ['semi-1', 'semi-2'],
            'distribution' => 'by_source',
            'targetBySource' => ['group-a' => 'semi-2', 'group-b' => 'semi-1'],
            'qualifyCount' => 8,
            'qualifyScope' => 'per_round',
            'bestOfEachCountry' => 1,
        ];

        [$full, $balanced, $lostTarget, $mixed, $gone, $garbage] = $this->runInNode([
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => $step],
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => ['distribution' => 'balanced', 'targetBySource' => ['group-a' => 'semi-1'], 'bestOfEachCountry' => null] + $step],
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => ['targetRoundIds' => ['semi-1', 'gone'], 'distribution' => 'balanced'] + $step],
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => ['sourceRoundIds' => ['group-a', 'pairs'], 'targetRoundIds' => ['final', 'pairs', 'group-a'], 'distribution' => 'single'] + $step],
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => ['targetRoundIds' => ['gone']] + $step],
            ['fn' => 'prefillFromStep', 'rounds' => $rounds, 'step' => null],
        ]);

        self::assertSame([
            'sources' => ['group-a', 'group-b'],
            'targets' => ['semi-1', 'semi-2'],
            'distribution' => 'by_source',
            'targetBySource' => ['group-a' => 'semi-2', 'group-b' => 'semi-1'],
            'countryRule' => 1,
        ], $full);
        // The map is only for "by the round they come from"
        self::assertSame(['sources' => ['group-a', 'group-b'], 'targets' => ['semi-1', 'semi-2'], 'distribution' => 'balanced', 'targetBySource' => [], 'countryRule' => null], $balanced);
        // "Spread evenly" over one round left: the organiser chooses
        self::assertSame(['semi-1'], self::path($lostTarget, 'targets'));
        self::assertNull(self::path($lostTarget, 'distribution'));
        // The first source decides the category; a source can never be a target
        self::assertSame(['group-a'], self::path($mixed, 'sources'));
        self::assertSame(['final'], self::path($mixed, 'targets'));
        self::assertSame('single', self::path($mixed, 'distribution'));
        self::assertNull($gone);
        self::assertNull($garbage);
    }

    public function testTheDiffMarksTheSelectionAndUnmarksTheRestUnlessKept(): void
    {
        [$replace, $keep] = $this->runInNode([
            ['fn' => 'qualificationDiff', 'entries' => self::ENTRIES, 'selected' => ['A', 'B'], 'keepOthers' => false],
            ['fn' => 'qualificationDiff', 'entries' => self::ENTRIES, 'selected' => ['A', 'B'], 'keepOthers' => true],
        ]);

        self::assertSame(['mark' => ['B'], 'unmark' => ['C']], $replace);
        self::assertSame(['mark' => ['B'], 'unmark' => []], $keep);
    }

    public function testSeatThemNowGivesTheLowestFreeNumbersInSeedOrder(): void
    {
        $target = [
            ['ref' => 'x', 'tableNumber' => 1],
            ['ref' => 'n1', 'tableNumber' => null],
            ['ref' => 'n2', 'tableNumber' => null],
            ['ref' => 'n3', 'tableNumber' => 3],
            ['ref' => 'n4', 'tableNumber' => null],
            ['ref' => 'y', 'tableNumber' => null],
        ];

        [$fastest, $slowest, $empty] = $this->runInNode([
            ['fn' => 'seatAdvanced', 'targetEntries' => $target, 'refs' => ['n1', 'n2', 'n3', 'n4', 'gone']],
            ['fn' => 'seatAdvanced', 'targetEntries' => $target, 'refs' => ['n1', 'n2', 'n3', 'n4', 'gone'], 'slowestFirst' => true],
            ['fn' => 'seatAdvanced', 'targetEntries' => [['ref' => 'a', 'tableNumber' => null], ['ref' => 'b', 'tableNumber' => null]], 'refs' => ['b', 'a']],
        ]);

        // x keeps 1, n3 (seated meanwhile) keeps 3, y was there before - not part of the plan
        self::assertSame([['entry' => 'n1', 'from' => null, 'number' => 2], ['entry' => 'n2', 'from' => null, 'number' => 4], ['entry' => 'n4', 'from' => null, 'number' => 5]], $fastest);
        self::assertSame([['entry' => 'n4', 'from' => null, 'number' => 2], ['entry' => 'n2', 'from' => null, 'number' => 4], ['entry' => 'n1', 'from' => null, 'number' => 5]], $slowest);
        self::assertSame([['entry' => 'b', 'from' => null, 'number' => 1], ['entry' => 'a', 'from' => null, 'number' => 2]], $empty);
    }

    public function testAChangeIsSavedOnlyWhenTheServerSaysSo(): void
    {
        [$applied, $unchanged, $backToBase] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 100], 'server' => null],
                ['op' => 'take'],
                ['op' => 'snapshot'],
                ['op' => 'settle', 'index' => 0, 'status' => 'applied'],
                ['op' => 'snapshot'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'unchanged'],
                ['op' => 'snapshot'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'set', 'ref' => 'r1', 'field' => 'qualified', 'to' => false, 'server' => false],
                ['op' => 'snapshot'],
            ]],
        ]);

        self::assertSame([['clientChangeId' => 'c1', 'entry' => 'r1', 'field' => 'result', 'from' => null, 'to' => ['seconds' => 100]]], self::path($applied, 0, 'taken'));
        self::assertSame('sending', self::path($applied, 1, 'cells', 0, 'status'));
        self::assertSame([], self::path($applied, 2, 'cells'));
        self::assertSame([], self::path($unchanged, 1, 'cells'));
        self::assertSame([], self::path($backToBase, 0, 'cells'));
    }

    /**
     * A result online timing recorded by itself (venue.md §4): the organiser who types the very same value sends it - the
     * server makes it theirs, so "Keep puzzling" never takes it back. A result a person entered stays a no-op.
     */
    public function testTheSameValueTypedOverAnAutomaticResultIsSent(): void
    {
        $seven = ['seconds' => 7];
        [$adopted, $person, $typedBack, $editor] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => $seven, 'server' => $seven, 'adopt' => true],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'applied'],
                ['op' => 'snapshot'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => $seven, 'server' => $seven],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 8], 'server' => $seven, 'adopt' => true],
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => $seven, 'server' => $seven, 'adopt' => true],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'result', 'server' => $seven],
                ['op' => 'saveEditor', 'to' => $seven, 'adopt' => true],
                ['op' => 'take'],
            ]],
        ]);

        self::assertSame([['clientChangeId' => 'c1', 'entry' => 'r1', 'field' => 'result', 'from' => $seven, 'to' => $seven]], self::path($adopted, 0, 'taken'));
        self::assertSame([], self::path($adopted, 1, 'cells'), 'saved once the server said so');
        self::assertSame([], self::path($person, 0, 'taken'), 'a result a person entered: nothing to send');
        self::assertSame([['clientChangeId' => 'c1', 'entry' => 'r1', 'field' => 'result', 'from' => $seven, 'to' => $seven]], self::path($typedBack, 0, 'taken'), 'typed back before it was sent');
        self::assertSame([['clientChangeId' => 'c1', 'entry' => 'r1', 'field' => 'result', 'from' => $seven, 'to' => $seven]], self::path($editor, 1, 'taken'), 'the inline editor');
    }

    public function testNothingIsSavedWhenTheRequestFailsAndAReplayKeepsItsChangeId(): void
    {
        [$offline, $refused, $wholeRequestRefused] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'table_number', 'to' => 12, 'server' => null],
                ['op' => 'take'],
                ['op' => 'retryInFlight'],
                ['op' => 'snapshot'],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'table_number', 'to' => 3, 'server' => null],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'rejected', 'message' => 'Another entrant of this round has this table number.'],
                ['op' => 'snapshot'],
                ['op' => 'retry', 'ref' => 'r1', 'field' => 'table_number'],
                ['op' => 'snapshot'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['didNotStart' => true], 'server' => null],
                ['op' => 'take'],
                ['op' => 'failInFlight', 'message' => 'refused'],
                ['op' => 'snapshot'],
            ]],
        ]);

        self::assertSame('queued', self::path($offline, 1, 'cells', 0, 'status'));
        self::assertSame('c1', self::path($offline, 2, 'taken', 0, 'clientChangeId'));

        self::assertSame('error', self::path($refused, 1, 'cells', 0, 'status'));
        self::assertSame('Another entrant of this round has this table number.', self::path($refused, 1, 'cells', 0, 'message'));
        self::assertSame(['queued' => 0, 'sending' => 0, 'conflict' => 0, 'error' => 1, 'total' => 1], self::path($refused, 1, 'counts'));
        self::assertSame('queued', self::path($refused, 2, 'cells', 0, 'status'));

        self::assertSame('error', self::path($wholeRequestRefused, 1, 'cells', 0, 'status'));
        self::assertSame('refused', self::path($wholeRequestRefused, 1, 'cells', 0, 'message'));
    }

    /**
     * review2-b m6: 5 → 6 is refused while B holds 6 - "Swap them" sends both changes in one request, so the server
     * checks the numbers after the whole set.
     */
    public function testASwapOfTwoTablesGoesInOneRequest(): void
    {
        [$swap] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'a', 'field' => 'table_number', 'to' => 6, 'server' => 5],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'rejected', 'reason' => 'table_number_taken', 'message' => 'Another entrant of this round has this table number.'],
                // What "Swap them" does: the holder gets A's old number, A's refused change goes again
                ['op' => 'set', 'ref' => 'b', 'field' => 'table_number', 'to' => 5, 'server' => 6],
                ['op' => 'retry', 'ref' => 'a', 'field' => 'table_number'],
                ['op' => 'take'],
            ]],
        ]);

        self::assertSame([
            ['clientChangeId' => 'c1', 'entry' => 'a', 'field' => 'table_number', 'from' => 5, 'to' => 6],
            ['clientChangeId' => 'c2', 'entry' => 'b', 'field' => 'table_number', 'from' => 6, 'to' => 5],
        ], self::path($swap, 1, 'taken'));
    }

    /**
     * Browser verification BLOCKER 1: organiser A opens the result editor, organiser B saves that cell, the live update
     * reaches A's desk - A's save must still send what A saw as `from` (the server then answers a conflict), never B's
     * new value, which would overwrite B silently. The desk shows B's value next to the open editor instead.
     */
    public function testAnInlineEditorSendsWhatTheOrganiserSawWhenItOpened(): void
    {
        [$liveUpdate, $quiet, $keptMine, $ownValueSaved, $ownValueRefused] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'result', 'server' => ['seconds' => 4740]],
                // B's 1:20:00 arrives over Mercure while the editor is open
                ['op' => 'meanwhile', 'server' => ['seconds' => 4800], 'enteredBy' => ['playerId' => 'b', 'name' => 'Admin User']],
                ['op' => 'saveEditor', 'to' => ['seconds' => 4860]],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'table_number', 'server' => 4],
                ['op' => 'meanwhile', 'server' => 4],
                ['op' => 'saveEditor', 'to' => 7],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'result', 'server' => ['seconds' => 4740]],
                ['op' => 'meanwhile', 'server' => ['seconds' => 4800]],
                // "Keep mine" next to the editor: A has seen B's value
                ['op' => 'keepMineInEditor', 'server' => ['seconds' => 4800]],
                ['op' => 'saveEditor', 'to' => ['seconds' => 4860]],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                // A's own earlier value is on its way when the editor opens - and is saved meanwhile: no news
                ['op' => 'set', 'ref' => 'r1', 'field' => 'table_number', 'to' => 3, 'server' => null],
                ['op' => 'take'],
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'table_number', 'server' => null],
                ['op' => 'settle', 'index' => 0, 'status' => 'applied'],
                ['op' => 'meanwhile', 'server' => 3],
                ['op' => 'saveEditor', 'to' => 5],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                // ... or comes back as a conflict while the editor is open: shown next to it, kept only on request
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 100], 'server' => null],
                ['op' => 'take'],
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'result', 'server' => null],
                ['op' => 'settle', 'index' => 0, 'status' => 'conflict', 'current' => ['seconds' => 90], 'enteredBy' => ['playerId' => 'e', 'name' => 'Eva']],
                ['op' => 'meanwhile', 'server' => ['seconds' => 90]],
                ['op' => 'keepMineInEditor', 'server' => ['seconds' => 90]],
                ['op' => 'saveEditor', 'to' => ['seconds' => 110]],
                ['op' => 'take'],
            ]],
        ]);

        self::assertSame(['seconds' => 4740], self::path($liveUpdate, 0, 'seen'));
        self::assertSame(['current' => ['seconds' => 4800], 'enteredBy' => ['playerId' => 'b', 'name' => 'Admin User']], self::path($liveUpdate, 1, 'meanwhile'));
        // Saved anyway: `from` is what A saw - the server answers a conflict instead of overwriting B
        self::assertSame(['seconds' => 4740], self::path($liveUpdate, 2, 'taken', 0, 'from'));
        self::assertSame(['seconds' => 4860], self::path($liveUpdate, 2, 'taken', 0, 'to'));

        self::assertNull(self::path($quiet, 1, 'meanwhile'));
        self::assertSame(4, self::path($quiet, 2, 'taken', 0, 'from'));

        self::assertSame(['seconds' => 4800], self::path($keptMine, 2, 'taken', 0, 'from'));
        self::assertSame(['seconds' => 4860], self::path($keptMine, 2, 'taken', 0, 'to'));

        self::assertSame(3, self::path($ownValueSaved, 1, 'seen'));
        self::assertNull(self::path($ownValueSaved, 2, 'meanwhile'));
        self::assertSame(['from' => 3, 'to' => 5], array_intersect_key(self::rows(self::path($ownValueSaved, 3, 'taken'))[0], ['from' => 0, 'to' => 0]));

        self::assertSame(['current' => ['seconds' => 90], 'enteredBy' => ['playerId' => 'e', 'name' => 'Eva']], self::path($ownValueRefused, 2, 'meanwhile'));
        self::assertSame(['from' => ['seconds' => 90], 'to' => ['seconds' => 110]], array_intersect_key(self::rows(self::path($ownValueRefused, 3, 'taken'))[0], ['from' => 0, 'to' => 0]));
    }

    /**
     * Reliability F2 (D7): the result editor's pieces-missing count (toolkit T6) is sent with the count the editor showed
     * when it opened as `from` - a count another organiser saved meanwhile comes back as a conflict.
     */
    public function testTheMissingPiecesCountSendsWhatTheEditorShowedWhenItOpened(): void
    {
        [$missing] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'openEditor', 'ref' => 'r1', 'field' => 'missing_pieces', 'server' => 1],
                ['op' => 'meanwhile', 'server' => 3],
                ['op' => 'saveEditor', 'to' => 2],
                ['op' => 'take'],
            ]],
        ]);

        self::assertSame(1, self::path($missing, 0, 'seen'));
        self::assertSame(['current' => 3, 'enteredBy' => null], self::path($missing, 1, 'meanwhile'));
        self::assertSame(['from' => 1, 'to' => 2], array_intersect_key(self::rows(self::path($missing, 2, 'taken'))[0], ['from' => 0, 'to' => 0]));
    }

    public function testAConflictKeepsBothValuesUntilTheOrganiserDecides(): void
    {
        [$keepMine, $takeTheirs, $typedOver] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 100], 'server' => null],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'conflict', 'current' => ['seconds' => 90], 'enteredBy' => ['playerId' => 'p', 'name' => 'Eva']],
                ['op' => 'snapshot', 'shown' => ['ref' => 'r1', 'field' => 'result', 'server' => ['seconds' => 90]]],
                ['op' => 'keepMine', 'ref' => 'r1', 'field' => 'result'],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'conflict', 'current' => true],
                ['op' => 'discard', 'ref' => 'r1', 'field' => 'qualified'],
                ['op' => 'snapshot'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 100], 'server' => null],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'conflict', 'current' => ['seconds' => 90]],
                ['op' => 'set', 'ref' => 'r1', 'field' => 'result', 'to' => ['seconds' => 110], 'server' => ['seconds' => 90]],
                ['op' => 'snapshot'],
            ]],
        ]);

        self::assertSame('conflict', self::path($keepMine, 1, 'cells', 0, 'status'));
        self::assertSame(['current' => ['seconds' => 90], 'enteredBy' => ['playerId' => 'p', 'name' => 'Eva'], 'enteredAt' => null], self::path($keepMine, 1, 'cells', 0, 'conflict'));
        // The desk keeps showing the organiser's value next to theirs
        self::assertSame(['seconds' => 100], self::path($keepMine, 1, 'shown'));
        // Keep mine = sent again, now from what somebody else saved
        self::assertSame(['clientChangeId' => 'c2', 'entry' => 'r1', 'field' => 'result', 'from' => ['seconds' => 90], 'to' => ['seconds' => 100]], self::path($keepMine, 2, 'taken', 0));

        self::assertSame([], self::path($takeTheirs, 1, 'cells'));

        self::assertSame(['seconds' => 90], self::path($typedOver, 1, 'cells', 0, 'base'));
        self::assertSame(['seconds' => 110], self::path($typedOver, 1, 'cells', 0, 'to'));
        self::assertSame('queued', self::path($typedOver, 1, 'cells', 0, 'status'));
    }

    public function testAValueChangedWhileTheFirstIsOnItsWayFollowsIt(): void
    {
        [$chained, $limited] = $this->runInNode([
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'table_number', 'to' => 5, 'server' => null],
                ['op' => 'take'],
                ['op' => 'set', 'ref' => 'r1', 'field' => 'table_number', 'to' => 7, 'server' => null],
                ['op' => 'take'],
                ['op' => 'settle', 'index' => 0, 'status' => 'applied'],
                ['op' => 'take'],
            ]],
            ['fn' => 'pending', 'steps' => [
                ['op' => 'set', 'ref' => 'r1', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'set', 'ref' => 'r2', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'set', 'ref' => 'r3', 'field' => 'qualified', 'to' => true, 'server' => false],
                ['op' => 'take', 'limit' => 2],
                ['op' => 'take', 'limit' => 2],
            ]],
        ]);

        // Nothing goes twice at once; after the first answer the second value goes, from the first
        self::assertSame([], self::path($chained, 1, 'taken'));
        self::assertSame([['clientChangeId' => 'c2', 'entry' => 'r1', 'field' => 'table_number', 'from' => 5, 'to' => 7]], self::path($chained, 2, 'taken'));

        self::assertSame(['r1', 'r2'], array_column(self::rows(self::path($limited, 0, 'taken')), 'entry'));
        self::assertSame(['r3'], array_column(self::rows(self::path($limited, 1, 'taken')), 'entry'));
    }

    /**
     * Competition toolkit A4 - the per-puzzle editor of `pick` rounds and the groups of PendingChanges
     * (tests/official-results-desk/puzzles.mjs): a `result` + `puzzles` pair is never split, the total is computed by
     * official_results_puzzles.js, keep mine / try again / discard act on both, clearing a record, hidden puzzles by label.
     */
    public function testPickRoundEditorAndGroupsSuitePasses(): void
    {
        [$result] = $this->runInNode([['fn' => 'suite', 'name' => 'puzzles']]);

        self::assertIsArray($result);
        self::assertSame([], $result['failures'] ?? null, (string) json_encode($result['failures'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        self::assertGreaterThan(8, $result['passed'] ?? 0);
    }

    /**
     * Solved in advance and accepted: the result comes in by itself after the round, so nobody is asked for a time
     */
    public function testWhoeversResultComesInAfterTheRoundIsNotMissingWhenPublishing(): void
    {
        $entry = static fn (string $id, null|int $seconds): array => ['ref' => 'participant_round:' . $id, 'result' => $seconds === null ? null : ['seconds' => $seconds]];
        $entries = [$entry('a', 600), $entry('b', null), $entry('c', null), $entry('d', 700)];

        // `d` was typed in by a host meanwhile: there, not awaited
        self::assertSame(
            [
                ['missing' => ['participant_round:c'], 'held' => 1, 'unchecked' => []],
                ['missing' => ['participant_round:b', 'participant_round:c'], 'held' => 0, 'unchecked' => []],
                ['missing' => ['participant_round:b', 'participant_round:c'], 'held' => 0, 'unchecked' => []],
                // Sent, and nobody looked at it yet: not missing a time
                ['missing' => [], 'held' => 1, 'unchecked' => ['participant_round:c']],
            ],
            $this->runInNode([
                ['fn' => 'missingAtPublish', 'entries' => $entries, 'held' => '["participant_round:B","participant_round:d"]'],
                ['fn' => 'missingAtPublish', 'entries' => $entries, 'held' => null],
                ['fn' => 'missingAtPublish', 'entries' => $entries, 'held' => '{'],
                ['fn' => 'missingAtPublish', 'entries' => $entries, 'held' => '["participant_round:b"]', 'unchecked' => '["participant_round:C","participant_round:a"]'],
            ]),
        );
    }

    /**
     * The controller itself runs in no test: the line once stood in another method, where `held` does not exist, and the desk
     * never started
     */
    public function testTheQuestionBeforePublishingSaysHowManyComeInLater(): void
    {
        $controller = (string) file_get_contents(__DIR__ . '/../assets/controllers/results_desk_controller.js');
        self::assertSame(1, preg_match('/\n    openPublish\(event\) \{\n(.*?)\n    \}\n/s', $controller, $method));
        self::assertStringContainsString('const { missing, held, unchecked } = missingAtPublish(', $method[1]);
        self::assertStringContainsString('data-publish-held', $method[1]);
        self::assertSame(1, substr_count($controller, 'data-publish-held'));
    }

    /**
     * "Also reveal" says how far each puzzle comes out - and the page carries every text the script asks for
     */
    public function testAlsoRevealSaysWhatAnotherRoundStillKeeps(): void
    {
        $until = '2027-01-16T18:00:00+00:00';
        $cases = [];

        foreach ([['everywhere', null], ['event', null], ['event', $until], ['name_everywhere', $until], ['event', '9999-12-31T00:00:00+00:00'], ['name_everywhere', '9999-12-31T00:00:00+00:00']] as [$scope, $hiddenUntil]) {
            $cases[] = ['fn' => 'revealScope', 'puzzle' => ['name' => 'Harbour Lights', 'scope' => $scope, 'hiddenElsewhereUntil' => $hiddenUntil]];
        }

        $texts = $this->runInNode($cases);
        self::assertSame([
            ['key' => 'reveal_scope_everywhere', 'until' => null],
            ['key' => 'reveal_scope_event', 'until' => null],
            ['key' => 'reveal_kept_event', 'until' => $until],
            ['key' => 'reveal_kept_name_everywhere', 'until' => $until],
            ['key' => 'reveal_kept_event_manual', 'until' => null],
            ['key' => 'reveal_kept_name_everywhere_manual', 'until' => null],
        ], $texts);

        $desk = (string) file_get_contents(__DIR__ . '/../templates/official_results/results_desk.html.twig');
        $controller = (string) file_get_contents(__DIR__ . '/../assets/controllers/results_desk_controller.js');
        self::assertStringContainsString('const { key, until } = revealScope(puzzle);', $controller);

        foreach (array_column($texts, 'key') as $key) {
            self::assertStringContainsString($key . ': ', $desk);
        }
    }

    public function testDeskMomentsCarryTheDateUnlessOnTheRoundsDayToday(): void
    {
        $round = '2027-01-16T18:00:00+01:00';
        $context = ['fn' => 'formatDeskMoment', 'zone' => 'Europe/Prague', 'locale' => 'en-GB', 'roundStartsAt' => $round];

        [$onRoundDayToday, $beforeTheRound, $onRoundDayLater, $withoutRound, $invalid] = $this->runInNode([
            [...$context, 'iso' => '2027-01-16T17:05:00+01:00', 'now' => '2027-01-16T19:00:00+01:00'],
            // Entered today (a test run on 12 Dec) for a round on 16 Jan - never a bare 17:05 that reads as the 16th
            [...$context, 'iso' => '2026-12-12T17:05:00+01:00', 'now' => '2026-12-12T18:00:00+01:00'],
            [...$context, 'iso' => '2027-01-16T17:05:00+01:00', 'now' => '2027-01-20T09:00:00+01:00'],
            ['fn' => 'formatDeskMoment', 'zone' => 'Europe/Prague', 'locale' => 'en-GB', 'iso' => '2027-01-16T17:05:00+01:00', 'now' => '2027-01-16T19:00:00+01:00'],
            [...$context, 'iso' => 'nonsense', 'now' => '2027-01-16T19:00:00+01:00'],
        ]);

        self::assertSame('17:05', $onRoundDayToday);
        self::assertIsString($beforeTheRound);
        self::assertStringContainsString('12 Dec', $beforeTheRound);
        self::assertStringContainsString('17:05', $beforeTheRound);
        self::assertStringNotContainsString('2026', $beforeTheRound, 'The current year is left out');
        self::assertIsString($onRoundDayLater);
        self::assertStringContainsString('16 Jan', $onRoundDayLater);
        self::assertSame('17:05', $withoutRound);
        self::assertSame('', $invalid);
    }

    /**
     * @param list<array<string, mixed>> $cases
     * @return list<mixed>
     */
    private function runInNode(array $cases): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/official-results-desk-harness.mjs']);
        $process->setInput((string) json_encode($cases, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<mixed> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
    private static function path(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return array<array<mixed>>
     */
    private static function rows(mixed $value): array
    {
        self::assertIsArray($value);

        foreach ($value as $row) {
            self::assertIsArray($row);
        }

        /** @var array<array<mixed>> $value */
        return $value;
    }
}
