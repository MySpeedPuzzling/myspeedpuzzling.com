<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ImageEstimateEvaluation;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EvaluateImageEstimates;
use SpeedPuzzling\Web\Message\RecordPuzzleDifficultyEstimates;
use SpeedPuzzling\Web\Query\GetLatestImageEstimateEvaluation;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ImageEstimates\ImageEstimateEvaluator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ImageEstimates\ImageEstimateGate;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\Evaluation\RecordPath;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\ImageEstimates\GateV2Numbers;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Value\ImageKind;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\PuzzleDifficultyEstimateInput;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The gate record of the picture-based estimates (EvaluateImageEstimates) from stored side-by-side rows, and the gate
 * reading it (ImageEstimateGate) - failing closed. The numbers themselves: ImageEstimateEvaluatorTest.
 */
final class EvaluateImageEstimatesHandlerTest extends KernelTestCase
{
    use FitsThePredictionModel;

    /** The estimates this test pushes: "<model> <model version>" (ImagePriorInput::generation()) */
    private const string GENERATION = 'ridge-siglip2-full 1.0.0';

    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->database = $container->get(Connection::class);
        $this->messageBus = $container->get(MessageBusInterface::class);

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->fitPredictionModel();

        foreach ([PuzzleFixture::PUZZLE_500_05 => 0.3, PuzzleFixture::PUZZLE_500_04 => 0.2] as $puzzleId => $log) {
            $image = 'box-' . $puzzleId . '.jpg';
            $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);
            $this->messageBus->dispatch(new RecordPuzzleDifficultyEstimates([
                new PuzzleDifficultyEstimateInput($puzzleId, 'ridge-siglip2-full', '1.0.0', $log, $log - 0.2, $log + 0.25, true, 4979, PuzzleImageFingerprint::of($image), null),
            ]));
        }

        // Two first tries of PLAYER_REGULAR with image rows: PUZZLE_500_05 (2 indices), PUZZLE_500_04 (none)
        $this->addSoloTime(PuzzleFixture::PUZZLE_500_05, '00:45:00');
        $this->addSoloTime(PuzzleFixture::PUZZLE_500_04, '00:50:00');
    }

    public function testStoresTheGateRecordPerSizeGroupAndImageKind(): void
    {
        $evaluation = $this->evaluate();

        self::assertSame(TimePredictionCalculator::MODEL_VERSION, $evaluation->modelVersion);
        self::assertSame(10, $evaluation->measuredMinIndices);
        self::assertSame($evaluation->id->toString(), self::getContainer()->get(GetLatestImageEstimateEvaluation::class)->latest()?->id);

        self::assertSame(2, $evaluation->overall['rows']);
        self::assertSame(2, $evaluation->overall['puzzles']);
        self::assertSame(2, $evaluation->overall['pairedRows'], 'Statistical and blend predicted both');
        self::assertSame(['0', '1-2'], array_column($evaluation->byK, 'k'));

        // No artwork analysis: the kind of its own, never pooled with the others
        self::assertCount(1, $evaluation->groups);
        self::assertSame(PiecesGroup::FiveHundred->value, $evaluation->groups[0]['sizeGroup']);
        self::assertSame(ImageKind::Unknown->value, $evaluation->groups[0]['imageKind']);
        self::assertSame(0, $evaluation->groups[0]['measuredPuzzles'], 'The fixtures measure no puzzle from 10 indices on');
    }

    /**
     * Only newer puzzles, never a suspicious time, never a secret puzzle, never a live row that had no estimate.
     */
    public function testLeavesOutWhatTheGatesDoNotMeasure(): void
    {
        $this->database->executeStatement("UPDATE puzzle SET added_at = " . TestClock::SQL_NOW . " - INTERVAL '2 years' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertSame(1, $this->evaluate()->overall['rows'], 'An older puzzle is out');
        self::assertSame(2, $this->evaluate(newerThanMonths: 36)->overall['rows']);

        $this->database->executeStatement("UPDATE puzzle_solving_time SET suspicious = true WHERE puzzle_id = :id AND player_id = :player", ['id' => PuzzleFixture::PUZZLE_500_05, 'player' => PlayerFixture::PLAYER_REGULAR]);
        self::assertSame(1, $this->evaluate(newerThanMonths: 36)->overall['rows'], 'A suspicious time is out');

        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = " . TestClock::SQL_NOW . " + INTERVAL '30 days' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_04]);
        self::assertSame(0, $this->evaluate(newerThanMonths: 36)->overall['rows'], 'A secret puzzle is out, whatever rows it has');
        self::assertSame([], $this->evaluate(newerThanMonths: 36)->groups);
    }

    /**
     * The gate fails closed: before any record, for a group that is not in it, for too few puzzles, for a record of
     * another model version, for an estimate generation the record did not measure - and opens for a group whose
     * stored numbers pass.
     */
    public function testTheGateReadsTheLatestRecordAndFailsClosed(): void
    {
        $gate = $this->gate();
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Unknown, self::GENERATION), 'No record yet');
        self::assertStringContainsString('no gate record', $gate->failuresFor(PiecesGroup::FiveHundred, ImageKind::Unknown, self::GENERATION)[0]);

        $this->evaluate();
        $gate->reset();
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Unknown, self::GENERATION), 'Too few measured puzzles');
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION), 'Not in the record');

        $passing = GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Flat->value, self::GENERATION);

        // A record of the first gate rules - however good its numbers - is never enough for gate v2
        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [$passing], gateVersion: 1);
        $gate->reset();
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION), 'A gate v1 record');
        self::assertStringContainsString('gate v1', $gate->failuresFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION)[0]);

        // A candidate time model's record is another subject: never the picture estimates' record
        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [$passing], subject: 'blend@3 vs statistical@3');
        $gate->reset();
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION), 'Another subject');

        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [$passing]);
        $gate->reset();
        self::assertTrue($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION));
        // A record vouches only for the estimate generation it measured: a derive model change stays closed until a
        // new record measured its estimates
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, 'ridge-siglip2-full 2.0.0'), 'Another estimate generation');
        self::assertStringContainsString('did not measure', $gate->failuresFor(PiecesGroup::FiveHundred, ImageKind::Flat, 'ridge-siglip2-full 2.0.0')[0]);
        self::assertFalse($gate->passesFor(PiecesGroup::Thousand, ImageKind::Flat, self::GENERATION), 'Per size group');
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Unknown, self::GENERATION), 'Per image kind');

        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION + 1, [$passing]);
        $gate->reset();
        self::assertFalse($gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION), 'A record of another model version');
    }

    /**
     * Gate v2: the record says so and carries the split moment; a group the previous record opened (for the same
     * estimate generations) stays open by hysteresis in the next record.
     */
    public function testTheRecordCarriesTheHonestyHysteresis(): void
    {
        $first = $this->evaluate();

        self::assertSame(ImageEstimateEvaluator::GATE_VERSION, $first->gateVersion);
        self::assertSame(ImageEstimateEvaluation::SUBJECT_IMAGE, $first->subject);
        self::assertNotNull($first->splitAt);
        self::assertFalse(RecordPath::at($first->groups, 0, 'calibration', 'previouslyOpen'), 'Two solves never open it');

        // The previous record opened 500 / unknown for the generation measured here
        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Unknown->value, self::GENERATION)]);
        self::assertTrue(RecordPath::at($this->evaluate()->groups, 0, 'calibration', 'previouslyOpen'));

        // ... for another generation: the opening is earned again
        $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Unknown->value, 'ridge-siglip2-full 2.0.0')]);
        self::assertFalse(RecordPath::at($this->evaluate()->groups, 0, 'calibration', 'previouslyOpen'));
    }

    /**
     * Gate v3: the record carries the shown candidate's own picture-only first tries (k = 0, difficulty from the
     * picture) under the size group, image kind and estimate generation the display path asks the gate for - a row
     * of another k or difficulty source is not one.
     */
    public function testTheRecordCarriesTheCandidatesPictureOnlyFirstTries(): void
    {
        $this->storeCandidateRow(PuzzleFixture::PUZZLE_500_04, k: 0, difficultySource: 'image');
        // Predicted from the puzzle's solves / shrunk toward the brand prior: not a picture-only prediction
        $this->storeCandidateRow(PuzzleFixture::PUZZLE_500_05, k: 2, difficultySource: 'shrunk');

        $evaluation = $this->evaluate();
        self::assertSame(3, $evaluation->gateVersion);
        $candidate = RecordPath::array($evaluation->groups, 0, 'candidate');

        self::assertSame(CandidatePredictionCalculator::MODEL_VERSION, $candidate['modelVersion']);
        self::assertSame(1, $candidate['rows']);
        // The key the gate is asked with: the estimate as the display path hydrates it (ImagePriorInput::generation())
        self::assertSame([self::GENERATION => 1], $candidate['estimateModels']);
        self::assertSame(ImageKind::Unknown->value, $evaluation->groups[0]['imageKind']);
        self::assertSame(1, RecordPath::at($candidate, 'skill', 0, 'rows'), 'Paired with the brand prior: the statistical row was at k = 0 too');

        // A suspicious time is out here too
        $this->database->executeStatement("UPDATE puzzle_solving_time SET suspicious = true WHERE puzzle_id = :id AND player_id = :player", ['id' => PuzzleFixture::PUZZLE_500_04, 'player' => PlayerFixture::PLAYER_REGULAR]);
        self::assertSame(0, RecordPath::at($this->evaluate()->overall, 'candidate', 'rows'));
    }

    /**
     * Gate v3 while the candidate model v7 is shown: the group opens only when the picture model's ranking AND the
     * candidate's own numbers pass; a gate v2 record (no candidate numbers), a candidate block of another version or
     * one that did not measure the estimate generation fail closed; while v3 is shown the v2 rules decide as before.
     */
    public function testWhileV7IsShownTheGateNeedsTheCandidatesOwnNumbers(): void
    {
        $v7 = new ImageEstimateGate(self::getContainer()->get(GetLatestImageEstimateEvaluation::class), 'v7');
        $v3 = $this->gate();
        $open = static fn (ImageEstimateGate $gate): bool => $gate->passesFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION);
        $store = function (array $group, int $gateVersion = ImageEstimateEvaluator::GATE_VERSION) use ($v3, $v7): void {
            $this->storeRecord(TimePredictionCalculator::MODEL_VERSION, [$group], $gateVersion);
            $v3->reset();
            $v7->reset();
        };
        $passing = GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Flat->value, self::GENERATION);

        $store($passing);
        self::assertTrue($open($v7), 'Both pass');
        self::assertTrue($open($v3));

        $store($passing, gateVersion: 2);
        self::assertFalse($open($v7), 'A gate v2 record has no candidate numbers');
        self::assertStringContainsString('gate v3', $v7->failuresFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION)[0]);
        self::assertTrue($open($v3), 'v3 shown: a gate v2 record still decides');

        $store(['candidate' => GateV2Numbers::candidate(self::GENERATION, ['skill' => GateV2Numbers::skill('0', ['maeCandidate' => 0.18])])] + $passing);
        self::assertFalse($open($v7), 'The candidate\'s own skill fails');
        self::assertTrue($open($v3));

        $store(['spearman' => 0.5] + $passing);
        self::assertFalse($open($v7), 'The picture model\'s ranking fails');

        $store(['candidate' => GateV2Numbers::candidate(self::GENERATION, ['modelVersion' => CandidatePredictionCalculator::MODEL_VERSION - 1])] + $passing);
        self::assertFalse($open($v7), 'A candidate block of another version');

        $store(['candidate' => GateV2Numbers::candidate('ridge-siglip2-full 2.0.0')] + $passing);
        self::assertFalse($open($v7), 'The candidate rows did not measure this estimate generation');
        self::assertStringContainsString('no candidate picture-only predictions', $v7->failuresFor(PiecesGroup::FiveHundred, ImageKind::Flat, self::GENERATION)[0]);

        // The candidate's hysteresis rides on the next record: the group the previous record opened, same generation
        $this->storeCandidateRow(PuzzleFixture::PUZZLE_500_04, k: 0, difficultySource: 'image');
        $store(GateV2Numbers::passing(PiecesGroup::FiveHundred->value, ImageKind::Unknown->value, self::GENERATION));
        self::assertTrue(RecordPath::at($this->evaluate()->groups, 0, 'candidate', 'calibration', 'previouslyOpen'));
    }

    private function storeCandidateRow(string $puzzleId, int $k, string $difficultySource): void
    {
        // The candidate's row carries the estimate it rested on like the image row of the same time (SolvingTimePredictor)
        $this->database->executeStatement(
            "INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high, difficulty_source, k_indices, image_model, image_model_version, image_kind, computed_at)
            SELECT :id, i.time_id, 'candidate', :version, 'live', true, 'statistical', 2800, 2500, 3100, 2200, 3500, :source, :k, i.image_model, i.image_model_version, i.image_kind, " . TestClock::SQL_NOW . "
            FROM solving_time_prediction i
            JOIN puzzle_solving_time pst ON pst.id = i.time_id
            WHERE i.predictor = 'image' AND pst.puzzle_id = :puzzle AND pst.player_id = :player",
            ['id' => Uuid::uuid7()->toString(), 'version' => CandidatePredictionCalculator::MODEL_VERSION, 'source' => $difficultySource, 'k' => $k, 'puzzle' => $puzzleId, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
    }

    private function evaluate(int $newerThanMonths = 12): ImageEstimateEvaluation
    {
        $evaluation = $this->messageBus->dispatch(new EvaluateImageEstimates($newerThanMonths))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(ImageEstimateEvaluation::class, $evaluation);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $evaluation;
    }

    private function gate(): ImageEstimateGate
    {
        return self::getContainer()->get(ImageEstimateGate::class);
    }

    /**
     * @param list<array<string, mixed>> $groups
     */
    private function storeRecord(int $modelVersion, array $groups, int $gateVersion = ImageEstimateEvaluator::GATE_VERSION, string $subject = ImageEstimateEvaluation::SUBJECT_IMAGE): void
    {
        // A second later than anything stored before: the latest record
        $this->database->executeStatement(
            "INSERT INTO image_estimate_evaluation (id, evaluated_at, model_version, newer_than, measured_min_indices, groups, overall, by_k, gate_version, subject)
            VALUES (:id, (SELECT COALESCE(MAX(evaluated_at), " . TestClock::SQL_NOW . ") FROM image_estimate_evaluation) + INTERVAL '1 second', :version, " . TestClock::SQL_NOW . " - INTERVAL '1 year', 10, CAST(:groups AS jsonb), '{}', '[]', :gateVersion, :subject)",
            ['id' => Uuid::uuid7()->toString(), 'version' => $modelVersion, 'groups' => json_encode($groups, JSON_THROW_ON_ERROR), 'gateVersion' => $gateVersion, 'subject' => $subject],
        );
    }

    private function addSoloTime(string $puzzleId, string $time): void
    {
        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
    }
}
