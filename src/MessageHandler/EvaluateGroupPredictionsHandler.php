<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EvaluateGroupPredictions;
use SpeedPuzzling\Web\Query\GetGroupLivePredictions;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionEvaluator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Value\GroupModelParameters;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupResultSetLoader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Read only: loads every pair/team result once, then per cut and variant fits the model before the cut and scores
 * everything after it (with --live also next to v1's stored live rows on the same results).
 */
#[AsMessageHandler]
readonly final class EvaluateGroupPredictionsHandler
{
    public function __construct(
        private GroupResultSetLoader $loader,
        private PredictionModelParametersProvider $parametersProvider,
        private GetGroupLivePredictions $getGroupLivePredictions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{splits: array<string, array<string, array{parameters: array<string, mixed>, groups: array<string, array<string, null|int|float>>, reliability: array<string, array<string, null|int|float>>, live: array<string, array<string, null|int|float>>}>>, seconds: array{load: float, fit_and_score: float}}
     */
    public function __invoke(EvaluateGroupPredictions $message): array
    {
        $startedAt = microtime(true);
        $set = $this->loader->load($this->clock->now());
        $live = $message->live ? $this->getGroupLivePredictions->byTime(1) : null;
        $loaded = microtime(true);
        $tau = $this->parametersProvider->current()->tau;
        $evaluator = new GroupPredictionEvaluator();
        $single = count($message->fitBefore) === 1 && count($message->variants) === 1;
        $splits = [];

        foreach ($message->fitBefore as $cut) {
            // Model v3's variants correct one v2 fit of the cut (the same base for every one of them - fitted once)
            $v2Base = null;

            foreach ($message->variants as $spec) {
                $variant = GroupPredictionEvaluator::variant($spec, $message->off);
                $v2Off = array_values(array_unique(array_diff($variant['off'], GroupModelParameters::V3_PARTS)));
                $shippedOff = array_values(array_unique(array_diff([...GroupPredictionModel::KILLED_PARTS, ...$message->off], GroupModelParameters::V3_PARTS)));
                sort($v2Off);
                sort($shippedOff);
                $sharesBase = $variant['version'] >= 3 && $v2Off === $shippedOff;

                if ($sharesBase && $v2Base === null) {
                    $v2Base = (new GroupPredictionModel())->fit($set, (float) $cut->getTimestamp(), $tau, $v2Off, 2);
                }

                $result = $evaluator->evaluate(
                    $set,
                    (float) $cut->getTimestamp(),
                    $message->until !== null ? (float) $message->until->getTimestamp() : null,
                    $tau,
                    $variant['off'],
                    $variant['version'],
                    $live,
                    reliability: $single,
                    v2Base: $sharesBase ? $v2Base : null,
                );
                $splits[$cut->format('Y-m-d')][$spec] = ['parameters' => $result['parameters']->toArray()] + $result;
                unset($result);
                gc_collect_cycles();
            }
        }

        return ['splits' => $splits, 'seconds' => ['load' => round($loaded - $startedAt, 1), 'fit_and_score' => round(microtime(true) - $loaded, 1)]];
    }
}
